<?php

// classify.php
//
// What a page, article or item is "about" taxonomically, from the scientific names
// found in its text (see tagging.php), using the Catalogue of Life classification in
// col.db (see import.php and match_name.php). The design is in ROADMAP.md under
// "Taxonomic classification".
//
// For a page:
//
//   1. Match each name to CoL (match_name()). Names CoL does not have are skipped. A name
//      that places one accepted taxon is unambiguous; one that places several (a
//      homonym: Morus the bird and Morus the plant) is set aside with its candidates.
//   2. Work out the majority lineage of the unambiguous names alone, so an ambiguous
//      name cannot help choose the lineage that then resolves it.
//   3. Resolve each homonym to the candidate sharing the deepest ancestor with that
//      lineage. If no candidate is clearly closer (a tie, or no context), the name is
//      left out.
//   4. The page is about every clade holding at least ABOUT_THRESHOLD of its resolved
//      names; its about lineages are the deepest such clades.
//
// Index fields this gives (see page_taxa()):
//
//   name_ids    the accepted CoL ID of each resolved name (distinct), so a search for
//               any synonym is a term query on its accepted ID
//   about_path  every prefix of each about lineage, as IDs joined by "/":
//               ["CS5HF", "CS5HF/N", "CS5HF/N/CH2", ...]. A term query on a prefix finds
//               everything at or under that taxon; a terms aggregation with
//               include "<prefix>/[^/]+" gives its children with counts.
//   about_labels  the name and rank of every ID in about_path, as an object
//               {"N": {"name": "Animalia", "rank": "kingdom"}, ...}, stored but not
//               indexed, so the website can label paths without col.db, which is for
//               the pipeline only
//   about_names the names in about_labels, keyword (case and accents folded), to go to
//               a taxon by name
//
// Parts and items get theirs from their pages' name_ids (see about_paths_for_ids()),
// each taxon weighted by the number of pages it is on.

require_once (dirname(__FILE__) . '/match_name.php');

// A clade a page is about holds at least this share of its names. Above 0.5 a page has
// at most one lineage; at 0.3 a faunal list half birds and half beetles is about both,
// rather than about Animalia.
define('ABOUT_THRESHOLD', 0.3);

// Separates the IDs in a path string. CoL IDs are short and alphanumeric.
define('TAXON_PATH_SEPARATOR', '/');

//----------------------------------------------------------------------------------------
// The clades holding at least $threshold of the weight, as the deepest such lineages
// (arrays of IDs from the root). $lineages is a list of array(path, weight), path being
// an array of IDs from the root. A lineage holds its own node and every node above it,
// so the counts below a node never exceed its own.
function about_lineages($lineages, $threshold = ABOUT_THRESHOLD)
{
	$support = array();   // prefix string => weight
	$paths   = array();   // prefix string => path
	$total   = 0;

	foreach ($lineages as $lineage)
	{
		list($path, $weight) = $lineage;
		$total += $weight;

		$prefix = array();
		foreach ($path as $id)
		{
			$prefix[] = $id;
			$key = implode(TAXON_PATH_SEPARATOR, $prefix);

			if (!isset($support[$key]))
			{
				$support[$key] = 0;
				$paths[$key]   = $prefix;
			}
			$support[$key] += $weight;
		}
	}

	if ($total == 0)
	{
		return array();
	}

	// Clades with enough support
	$kept = array();
	foreach ($support as $key => $weight)
	{
		if ($weight >= $threshold * $total)
		{
			$kept[$key] = true;
		}
	}

	// The deepest: a kept clade with no kept clade below it. Its parent is kept too
	// (it has at least as much weight), so it is enough to strike out every parent.
	foreach (array_keys($kept) as $key)
	{
		$path = $paths[$key];
		array_pop($path);
		if (count($path) > 0)
		{
			unset($kept[implode(TAXON_PATH_SEPARATOR, $path)]);
		}
	}

	$result = array();
	foreach (array_keys($kept) as $key)
	{
		$result[] = $paths[$key];
	}

	return $result;
}

//----------------------------------------------------------------------------------------
// Every prefix of the lineages, as path strings, without repeats
function lineage_prefixes($lineages)
{
	$prefixes = array();

	foreach ($lineages as $path)
	{
		$prefix = array();
		foreach ($path as $id)
		{
			$prefix[] = $id;
			$prefixes[implode(TAXON_PATH_SEPARATOR, $prefix)] = true;
		}
	}

	return array_keys($prefixes);
}

//----------------------------------------------------------------------------------------
// How many IDs two paths share from the root
function common_depth($a, $b)
{
	$n = min(count($a), count($b));

	for ($i = 0; $i < $n; $i++)
	{
		if ($a[$i] !== $b[$i])
		{
			return $i;
		}
	}

	return $n;
}

//----------------------------------------------------------------------------------------
// Resolve a page's names to CoL. Returns name => array(acceptedID, path, how), how being
// "unique" (one candidate) or "context" (a homonym settled by the page's other names);
// names CoL does not have, and homonyms the page does not settle, are left out.
function resolve_names($names)
{
	$resolved  = array();
	$ambiguous = array();   // name => candidates, each array(acceptedID, path)

	foreach ($names as $name)
	{
		$candidates = array();
		foreach (match_name($name) as $hit)
		{
			// A path is missing only if the accepted taxon is not in the tree, which
			// does not happen in the 2026-10-16_XR release; skip it if it does
			if ($hit->path)
			{
				$candidates[] = array($hit->acceptedID, json_decode($hit->path));
			}
		}

		if (count($candidates) == 1)
		{
			$resolved[$name] = array($candidates[0][0], $candidates[0][1], 'unique');
		}
		elseif (count($candidates) > 1)
		{
			$ambiguous[$name] = $candidates;
		}
	}

	if (count($ambiguous) > 0 && count($resolved) > 0)
	{
		// The majority lineage of the unambiguous names (at most one, as the threshold
		// is over a half)
		$lineages = array();
		foreach ($resolved as $r)
		{
			$lineages[] = array($r[1], 1);
		}
		$majority = about_lineages($lineages, 0.501);
		$majority = count($majority) > 0 ? $majority[0] : array();

		foreach ($ambiguous as $name => $candidates)
		{
			$best = null;
			$best_depth = 0;
			$tie = false;

			foreach ($candidates as $candidate)
			{
				$depth = common_depth($candidate[1], $majority);
				if ($depth > $best_depth)
				{
					$best = $candidate;
					$best_depth = $depth;
					$tie = false;
				}
				elseif ($depth == $best_depth)
				{
					$tie = true;
				}
			}

			if ($best && !$tie)
			{
				$resolved[$name] = array($best[0], $best[1], 'context');
			}
		}
	}

	return $resolved;
}

//----------------------------------------------------------------------------------------
// The CoL fields for a page with these names (taxonfinder's, distinct), as an array
// with every field, those with nothing being null, so it can be used as a partial
// update that also clears them (as page_fields() in tagging.php does).
function page_taxa($names)
{
	$fields = array('name_ids' => null, 'about_path' => null, 'about_labels' => null, 'about_names' => null);

	if (!$names)
	{
		return $fields;
	}

	$resolved = resolve_names($names);

	if (count($resolved) == 0)
	{
		return $fields;
	}

	$ids      = array();
	$lineages = array();
	foreach ($resolved as $r)
	{
		$ids[$r[0]] = true;
		$lineages[] = array($r[1], 1);
	}

	$fields['name_ids'] = array_map('strval', array_keys($ids));

	return array_merge($fields, about_fields(about_lineages($lineages)));
}

//----------------------------------------------------------------------------------------
// about_path, about_labels and about_names for these lineages (see above), each null if
// there are none
function about_fields($lineages)
{
	$fields = array('about_path' => null, 'about_labels' => null, 'about_names' => null);

	if (count($lineages) == 0)
	{
		return $fields;
	}

	$ids = array();
	foreach ($lineages as $path)
	{
		$ids = array_merge($ids, $path);
	}

	$labels = array();
	$names  = array();
	foreach (taxon_labels($ids) as $id => $label)
	{
		$labels[(string)$id] = array('name' => $label[0], 'rank' => $label[1]);
		$names[$label[0]] = true;
	}

	$fields['about_path']   = lineage_prefixes($lineages);
	// An object even if every ID looked like a number, which PHP would make a list
	$fields['about_labels'] = (object)$labels;
	$fields['about_names']  = array_map('strval', array_keys($names));

	return $fields;
}

//----------------------------------------------------------------------------------------
// The paths (arrays of IDs from the root) of accepted taxa, as ID => path; IDs with no
// path are left out
function taxon_paths($ids)
{
	$result = array();

	foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk)
	{
		$sql = 'SELECT ID, path_json FROM taxon_paths WHERE ID IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';

		foreach (col_db_get($sql, $chunk) as $row)
		{
			$result[$row->ID] = json_decode($row->path_json);
		}
	}

	return $result;
}

//----------------------------------------------------------------------------------------
// about_path, about_labels and about_names for a part or item (see about_fields()), from
// its pages' name_ids: $counts is accepted ID => the number of its pages with that ID
function about_fields_for_ids($counts)
{
	$paths = taxon_paths(array_keys($counts));

	$lineages = array();
	foreach ($counts as $id => $count)
	{
		if (isset($paths[$id]))
		{
			$lineages[] = array($paths[$id], $count);
		}
	}

	return about_fields(about_lineages($lineages));
}

//----------------------------------------------------------------------------------------
// Names and ranks for taxa, as ID => array(name, rank), for labelling paths. The same
// high-level taxa label nearly every page, so labels are kept once looked up.
function taxon_labels($ids)
{
	static $cache = array();

	$result  = array();
	$missing = array();
	foreach (array_unique($ids) as $id)
	{
		if (isset($cache[$id]))
		{
			$result[$id] = $cache[$id];
		}
		else
		{
			$missing[] = $id;
		}
	}

	// Keep the cache to a size that is no trouble
	if (count($cache) > 200000)
	{
		$cache = array();
	}

	foreach (array_chunk($missing, 500) as $chunk)
	{
		$sql = 'SELECT ID, scientificName, rank FROM nameusage WHERE ID IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')';

		foreach (col_db_get($sql, $chunk) as $row)
		{
			$result[$row->ID] = array($row->scientificName, isset($row->rank) ? $row->rank : '');
			$cache[$row->ID]  = $result[$row->ID];
		}
	}

	return $result;
}

//----------------------------------------------------------------------------------------
// The Elasticsearch id of a name's document (see name_document()): fixed by the name as
// taxonfinder gives it, so the website can fetch the documents for a page's names in one
// request
function name_document_id($name)
{
	return 'name_' . md5($name);
}

//----------------------------------------------------------------------------------------
// A document for a scientific name found in BHL text, so the website can say what CoL
// makes of it without col.db: null if CoL does not have it. One document per name, a
// homonym's holding every taxon it can be (see match_name(); misapplied names are left
// out).
//
//   type          "name"
//   name          the name as taxonfinder gives it (so it can be found from pages'
//                 names), with name.sort for lookup ignoring case and accents
//   name_ids      the accepted ID of each taxon it can be
//   about_path    every prefix of those taxa's lineages (see page_taxa()), so names in
//                 a taxon can be found as pages are
//   about_labels  the name and rank of each ID in about_path
//   usages        stored, not indexed: for each taxon it can be, {id: the CoL name
//                 usage, name: as CoL spells it, status (accepted, provisionally
//                 accepted, synonym, ambiguous synonym), accepted_id, path: the
//                 accepted taxon's lineage, IDs joined by "/"}, accepted first
function name_document($name)
{
	$usages   = array();
	$lineages = array();
	$ids      = array();

	foreach (match_name($name) as $hit)
	{
		if (!$hit->path)
		{
			continue;
		}

		$path = json_decode($hit->path);

		$usages[] = array(
			'id'          => (string)$hit->ID,
			'name'        => $hit->name,
			'status'      => $hit->status,
			'accepted_id' => (string)$hit->acceptedID,
			'path'        => implode(TAXON_PATH_SEPARATOR, $path),
		);
		$lineages[] = $path;
		$ids[] = (string)$hit->acceptedID;
	}

	if (count($usages) == 0)
	{
		return null;
	}

	$about = about_fields($lineages);

	return array(
		'type'         => 'name',
		'name'         => $name,
		'name_ids'     => $ids,
		'about_path'   => $about['about_path'],
		'about_labels' => $about['about_labels'],
		'usages'       => $usages,
	);
}

//----------------------------------------------------------------------------------------
// test: php classify.php "Morus" "Larus argentatus" ...
if (PHP_SAPI == 'cli' && realpath($argv[0]) == __FILE__)
{
	$names = array_slice($argv, 1);
	if (count($names) == 0)
	{
		$names = array('Morus', 'Larus argentatus', 'Sula leucogaster', 'Apus', 'Fregata minor', 'Notanamea');
	}

	$resolved = resolve_names($names);
	$labels = taxon_labels(array_merge(...array_map(function ($r) { return $r[1]; }, array_values($resolved)) ?: array(array())));

	foreach ($names as $name)
	{
		echo str_pad($name, 24) . (isset($resolved[$name]) ? $resolved[$name][2] . ' -> ' . $labels[$resolved[$name][0]][0] : 'not resolved') . "\n";
	}

	$fields = page_taxa($names);
	echo "\nabout:\n";
	foreach ((array)$fields['about_path'] as $prefix)
	{
		$ids = explode(TAXON_PATH_SEPARATOR, $prefix);
		$id  = end($ids);
		echo '  ' . str_repeat('  ', count($ids) - 1) . $labels[$id][0] . ' (' . $labels[$id][1] . ")\n";
	}
}

?>
