<?php

// load-annotations.php
//
// Add what is found in page text (see tagging.php: latitude and longitude pairs, and
// scientific names) to the pages already in the index, and roll it up to parts and
// items.
//
//   php load-annotations.php                     tag pages, then roll up
//   php load-annotations.php --tag               only tag pages
//   php load-annotations.php --rollup            only roll up
//   php load-annotations.php --tag --slice 0/4   a quarter of the pages; run 0/4 to 3/4
//                                                side by side, then --rollup
//   php load-annotations.php --tag --limit 10000 --dry-run
//   php load-annotations.php --classify          re-match pages' names to the Catalogue
//                                                of Life, then roll up (after a new CoL
//                                                release, or a change to classify.php)
//   php load-annotations.php --names             a document for each scientific name
//                                                on pages that CoL has (see below)
//   php load-annotations.php --item 309167       re-tag one item's pages and roll up
//                                                (after taxonfinder changes, to check)
//
// Options:
//   --tag        give each page with text its locations, names, new_names and
//                annotations (see tagging.php), and take them from pages that no
//                longer have any. Only pages that change are updated, so a re-run is
//                cheap.
//   --classify   give each page with names its name_ids and about_ fields (see
//                bhlcol/classify.php) from the names already in the index, without
//                running taxonfinder again. Only pages that change are updated.
//   --rollup     give each part and item the distinct locations, names, new_names and
//                name_ids of its pages, and about_ fields from its pages' name_ids,
//                and take them from any that no longer have any. Run after
//                load-metadata.php, which replaces part and item documents.
//   --names      write a document (type "name", see name_document() in
//                bhlcol/classify.php) for each distinct name on pages that CoL has:
//                its status, accepted taxon and lineage, so the website can go from a
//                printed name (a synonym, say) to its taxon without col.db. Documents
//                for names no longer on any page, or no longer in CoL, are deleted. Run
//                after --tag or --classify (or a load), and after a new CoL release.
//   --slice i/n  tag (or classify) only slice i of n of the pages (Elasticsearch sliced search), to
//                run several at once
//   --item N     tag only the pages of item N (BHL's number); with no --tag or --rollup,
//                also roll up (which is always the whole index)
//   --limit N    tag at most N pages (for trying it out)
//   --dry-run    count, but change nothing
//
// load-ocr.php tags pages as it loads them, so --tag is for an index loaded before
// that, or after geotag.php or taxonfinder changes; --rollup is needed after every load.
//
// Pages are read from a point in time, so the updates made while reading do not move
// pages in or out of what is read.

// Command line only
if (PHP_SAPI != 'cli')
{
	exit(1);
}

error_reporting(E_ALL);
ini_set('memory_limit', '2G');

require_once (dirname(__FILE__) . '/config.inc.php');
require_once (dirname(__FILE__) . '/elastic.php');
require_once (dirname(__FILE__) . '/tagging.php');

// The fields tagging adds to pages; all but annotations and the about_ fields are rolled
// up as they are (parts and items get about_ fields of their own, from name_ids)
define('TAG_FIELDS', 'locations,names,new_names,annotations,name_ids,about_path,about_labels,about_names');
define('ROLLUP_FIELDS', 'locations,names,new_names,name_ids');
define('CLASSIFY_FIELDS', 'name_ids,about_path,about_labels,about_names');
define('ABOUT_FIELDS', 'about_path,about_labels,about_names');

//----------------------------------------------------------------------------------------
// Call $callback with each batch of hits for $query, read from a point in time;
// $slice is array(i, n) or null
function scan($elastic, $query, $source, $callback, $size = 1000, $slice = null)
{
	// See recent changes (the index refreshes only every 30 s)
	$elastic->send('POST', '_refresh');

	$resp = $elastic->send('POST', '_pit?keep_alive=10m');
	if ($resp[0] != 200)
	{
		throw new Exception('Could not open a point in time (HTTP ' . $resp[0] . ')');
	}
	$pit = $resp[1]->id;

	$after = null;

	try
	{
		while (true)
		{
			$body = array(
				'size'    => $size,
				'query'   => $query,
				'_source' => $source,
				'pit'     => array('id' => $pit, 'keep_alive' => '10m'),
				'sort'    => array(array('_shard_doc' => 'asc')),
			);
			if ($slice)
			{
				$body['slice'] = array('id' => $slice[0], 'max' => $slice[1]);
			}
			if ($after)
			{
				$body['search_after'] = $after;
			}

			$resp = $elastic->send('POST', '/_search', json_encode($body));
			if ($resp[0] != 200)
			{
				throw new Exception('Search failed (HTTP ' . $resp[0] . '): ' . json_encode($resp[1]));
			}

			$pit  = $resp[1]->pit_id;
			$hits = $resp[1]->hits->hits;

			if (count($hits) == 0 || $callback($hits) === false)
			{
				break;
			}

			$after = end($hits)->sort;
		}
	}
	finally
	{
		$elastic->send('DELETE', '/_pit', json_encode(array('id' => $pit)));
	}
}

//----------------------------------------------------------------------------------------
// Partial updates, as id => fields (a field set to null is removed). Returns the number
// of documents not in the index, which are skipped (a page can name a part that has no
// document of its own).
function send_updates($elastic, $updates, $dry_run)
{
	if ($dry_run || count($updates) == 0)
	{
		return 0;
	}

	$lines = array();
	foreach ($updates as $id => $fields)
	{
		$lines[] = json_encode(array('update' => array('_id' => $id)));
		// OCR can hold bytes that are not UTF-8; they become U+FFFD rather than failing
		$lines[] = json_encode(array('doc' => $fields), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	list($code, $response) = $elastic->send('POST', '_bulk', implode("\n", $lines) . "\n", 'application/x-ndjson');

	if ($code != 200 || !$response)
	{
		throw new Exception('Bulk request failed with HTTP ' . $code . ': ' . substr(json_encode($response), 0, 1000));
	}

	$missing = 0;
	if (!empty($response->errors))
	{
		foreach ($response->items as $item)
		{
			$result = reset($item);
			if (isset($result->error))
			{
				if ($result->error->type == 'document_missing_exception')
				{
					$missing++;
				}
				else
				{
					throw new Exception('Update failed for ' . $result->_id . ': ' . json_encode($result->error));
				}
			}
		}
	}

	return $missing;
}

//----------------------------------------------------------------------------------------
// JSON with object keys sorted, to compare values regardless of key order (a partial
// update stores keys in another order than they were sent)
function canonical_json($value)
{
	$sort = function ($v) use (&$sort) {
		if (is_array($v))
		{
			$v = array_map($sort, $v);
			if (array_keys($v) !== range(0, count($v) - 1))
			{
				ksort($v);
			}
		}
		return $v;
	};

	return json_encode($sort(json_decode(json_encode($value), true)));
}

//----------------------------------------------------------------------------------------
// Tag every page that has text (or one slice of them)
function tag_pages($elastic, $limit, $dry_run, $slice, $itemid = 0)
{
	$stats = array('pages' => 0, 'with_points' => 0, 'with_names' => 0, 'names' => 0, 'with_new_names' => 0,
		'changed' => 0, 'unchanged' => 0);
	$started = microtime(true);
	$fields  = explode(',', TAG_FIELDS);

	$query = array('bool' => array('filter' => array(
		array('term' => array('type' => 'page')),
		array('exists' => array('field' => 'text')),
	)));
	if ($itemid)
	{
		$query['bool']['filter'][] = array('term' => array('itemid' => 'item_' . $itemid));
	}

	scan($elastic, $query, array_merge(array('text'), $fields), function ($hits) use ($elastic, $limit, $dry_run, $fields, &$stats, $started) {
		$updates = array();

		foreach ($hits as $hit)
		{
			$stats['pages']++;

			$new = page_fields($hit->_source->text);

			if ($new['locations'])   { $stats['with_points']++; }
			if ($new['names'])       { $stats['with_names']++; $stats['names'] += count($new['names']); }
			if ($new['new_names'])   { $stats['with_new_names']++; }

			$old = array();
			foreach ($fields as $field)
			{
				$old[$field] = isset($hit->_source->{$field}) ? $hit->_source->{$field} : null;
			}

			if (canonical_json($old) == canonical_json($new))
			{
				$stats['unchanged']++;
			}
			else
			{
				$stats['changed']++;
				$updates[$hit->_id] = $new;
			}

			if ($limit && $stats['pages'] >= $limit)
			{
				break;
			}
		}

		send_updates($elastic, $updates, $dry_run);

		if ($stats['pages'] % 50000 < count($hits))
		{
			fwrite(STDERR, sprintf("%s pages, %s with names, %.1f min\n",
				number_format($stats['pages']), number_format($stats['with_names']), (microtime(true) - $started) / 60));
		}

		return !($limit && $stats['pages'] >= $limit);
	}, 1000, $slice);

	$stats['minutes'] = round((microtime(true) - $started) / 60, 1);

	return $stats;
}

//----------------------------------------------------------------------------------------
// The values rolled up for one field (see rollup()): objects as they are, strings from
// the keys they are stored under (as strings, as PHP makes keys like "123" integers)
function rollup_values($by_key)
{
	if (!$by_key)
	{
		return null;
	}

	if (is_object(reset($by_key)))
	{
		return array_values($by_key);
	}

	return array_map('strval', array_keys($by_key));
}

//----------------------------------------------------------------------------------------
// Give every page with names (or one slice of them) its name_ids and about_path, from
// the names it has, and take them from pages that no longer have names
function classify_pages($elastic, $limit, $dry_run, $slice, $itemid = 0)
{
	$stats = array('pages' => 0, 'with_taxa' => 0, 'names' => 0, 'name_ids' => 0, 'changed' => 0, 'unchanged' => 0);
	$started = microtime(true);
	$fields  = explode(',', CLASSIFY_FIELDS);

	$query = array('bool' => array(
		'filter' => array(array('term' => array('type' => 'page'))),
		'should' => array(
			array('exists' => array('field' => 'names')),
			array('exists' => array('field' => 'name_ids')),
		),
		'minimum_should_match' => 1,
	));
	if ($itemid)
	{
		$query['bool']['filter'][] = array('term' => array('itemid' => 'item_' . $itemid));
	}

	scan($elastic, $query, array_merge(array('names'), $fields), function ($hits) use ($elastic, $limit, $dry_run, $fields, &$stats, $started) {
		$updates = array();

		foreach ($hits as $hit)
		{
			$stats['pages']++;

			$names = isset($hit->_source->names) ? $hit->_source->names : array();
			$new   = page_taxa($names);

			$stats['names'] += count($names);
			if ($new['name_ids'])
			{
				$stats['with_taxa']++;
				$stats['name_ids'] += count($new['name_ids']);
			}

			$old = array();
			foreach ($fields as $field)
			{
				$old[$field] = isset($hit->_source->{$field}) ? $hit->_source->{$field} : null;
			}

			if (canonical_json($old) == canonical_json($new))
			{
				$stats['unchanged']++;
			}
			else
			{
				$stats['changed']++;
				$updates[$hit->_id] = $new;
			}

			if ($limit && $stats['pages'] >= $limit)
			{
				break;
			}
		}

		send_updates($elastic, $updates, $dry_run);

		if ($stats['pages'] % 50000 < count($hits))
		{
			fwrite(STDERR, sprintf("%s pages, %s with CoL taxa, %.1f min\n",
				number_format($stats['pages']), number_format($stats['with_taxa']), (microtime(true) - $started) / 60));
		}

		return !($limit && $stats['pages'] >= $limit);
	}, 1000, $slice);

	$stats['minutes'] = round((microtime(true) - $started) / 60, 1);

	return $stats;
}

//----------------------------------------------------------------------------------------
// Index documents, as id => document (replacing any with that id)
function send_documents($elastic, $docs, $dry_run)
{
	if ($dry_run || count($docs) == 0)
	{
		return;
	}

	$lines = array();
	foreach ($docs as $id => $doc)
	{
		$lines[] = json_encode(array('index' => array('_id' => $id)));
		$lines[] = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	list($code, $response) = $elastic->send('POST', '_bulk', implode("\n", $lines) . "\n", 'application/x-ndjson');

	if ($code != 200 || !$response || !empty($response->errors))
	{
		throw new Exception('Bulk index failed with HTTP ' . $code . ': ' . substr(json_encode($response), 0, 1000));
	}
}

//----------------------------------------------------------------------------------------
// A document for each distinct name on pages that CoL has (see name_document() in
// bhlcol/classify.php), and none for any other name
function build_names($elastic, $limit, $dry_run)
{
	$stats = array('names' => 0, 'in_col' => 0, 'synonyms' => 0, 'homonyms' => 0, 'deleted' => 0);
	$started = microtime(true);

	// Ids written, to delete the rest after
	$written = array();

	$after = null;
	do
	{
		$composite = array(
			'size'    => 5000,
			'sources' => array(array('name' => array('terms' => array('field' => 'names')))),
		);
		if ($after)
		{
			$composite['after'] = $after;
		}

		$resp = $elastic->send('POST', '_search', json_encode(array(
			'size'  => 0,
			'query' => array('term' => array('type' => 'page')),
			'aggs'  => array('names' => array('composite' => $composite)),
		)));
		if ($resp[0] != 200)
		{
			throw new Exception('Search failed (HTTP ' . $resp[0] . '): ' . json_encode($resp[1]));
		}

		$agg     = $resp[1]->aggregations->names;
		$buckets = $agg->buckets;
		$after   = isset($agg->after_key) ? $agg->after_key : null;

		$docs = array();
		foreach ($buckets as $bucket)
		{
			$name = (string)$bucket->key->name;
			$stats['names']++;

			$doc = name_document($name);
			if ($doc)
			{
				$stats['in_col']++;
				if (count($doc['usages']) > 1)
				{
					$stats['homonyms']++;
				}
				elseif ($doc['usages'][0]['id'] != $doc['usages'][0]['accepted_id'])
				{
					$stats['synonyms']++;
				}

				$id = name_document_id($name);
				$docs[$id] = $doc;
				$written[$id] = true;
			}

			if ($limit && $stats['names'] >= $limit)
			{
				$after = null;
				break;
			}
		}

		send_documents($elastic, $docs, $dry_run);

		if ($stats['names'] % 100000 < count($buckets))
		{
			fwrite(STDERR, sprintf("%s names, %s in CoL, %.1f min\n",
				number_format($stats['names']), number_format($stats['in_col']), (microtime(true) - $started) / 60));
		}
	}
	while ($after);

	// Documents for names that are no longer on a page or in CoL (not after --limit,
	// which leaves most names unvisited)
	if (!$limit)
	{
		$stale = array();
		scan($elastic, array('term' => array('type' => 'name')), false, function ($hits) use (&$stale, $written) {
			foreach ($hits as $hit)
			{
				if (!isset($written[$hit->_id]))
				{
					$stale[] = $hit->_id;
				}
			}
		}, 5000);

		$stats['deleted'] = count($stale);

		if (!$dry_run)
		{
			foreach (array_chunk($stale, 1000) as $chunk)
			{
				$lines = array();
				foreach ($chunk as $id)
				{
					$lines[] = json_encode(array('delete' => array('_id' => $id)));
				}
				$elastic->send('POST', '_bulk', implode("\n", $lines) . "\n", 'application/x-ndjson');
			}
		}
	}

	$stats['minutes'] = round((microtime(true) - $started) / 60, 1);

	return $stats;
}

//----------------------------------------------------------------------------------------
// Give parts and items the distinct locations, names, new_names and name_ids of their
// pages, and an about_path from how many of their pages each taxon is on
function rollup($elastic, $dry_run)
{
	$fields = explode(',', ROLLUP_FIELDS);

	// Values by part and by item: owner => field => key => value
	$values = array();

	// Pages per taxon by part and by item, for about_path: owner => accepted ID => pages
	$taxon_pages = array();

	$should = array();
	foreach ($fields as $field)
	{
		$should[] = array('exists' => array('field' => $field));
	}
	$query = array('bool' => array(
		'filter' => array(array('term' => array('type' => 'page'))),
		'should' => $should,
		'minimum_should_match' => 1,
	));

	scan($elastic, $query, array_merge($fields, array('partid', 'itemid')), function ($hits) use (&$values, &$taxon_pages, $fields) {
		foreach ($hits as $hit)
		{
			$owners = isset($hit->_source->partid) ? $hit->_source->partid : array();
			$owners[] = $hit->_source->itemid;

			foreach ($fields as $field)
			{
				if (!isset($hit->_source->{$field}))
				{
					continue;
				}
				foreach ($hit->_source->{$field} as $value)
				{
					$key = is_object($value) ? $value->lat . ',' . $value->lon : $value;
					foreach ($owners as $owner)
					{
						if ($field == 'name_ids')
						{
							// Pages per taxon; the distinct name_ids are its keys
							$taxon_pages[$owner][$value] = isset($taxon_pages[$owner][$value]) ? $taxon_pages[$owner][$value] + 1 : 1;
						}
						elseif (is_object($value))
						{
							$values[$owner][$field][$key] = $value;
						}
						else
						{
							// A string is its own key; storing it again as the value
							// doubled the memory, which ran out over the whole index
							$values[$owner][$field][$key] = true;
						}
					}
				}
			}
		}
	}, 5000);

	// Parts and items that have any of the fields now, to take them from any that
	// should not
	$stale = array();

	$stale_should = array_merge($should, array(array('exists' => array('field' => 'about_path'))));
	$query = array('bool' => array(
		'filter' => array(array('terms' => array('type' => array('part', 'item')))),
		'should' => $stale_should,
		'minimum_should_match' => 1,
	));

	scan($elastic, $query, false, function ($hits) use (&$stale, $values) {
		foreach ($hits as $hit)
		{
			if (!isset($values[$hit->_id]))
			{
				$stale[] = $hit->_id;
			}
		}
	}, 5000);

	$stats = array('parts' => 0, 'items' => 0, 'missing' => 0, 'removed' => count($stale));

	$updates = array();
	// An owner whose pages have names CoL places has names too, so is in $values
	foreach ($values as $id => $by_field)
	{
		$stats[strpos($id, 'part_') === 0 ? 'parts' : 'items']++;

		$update = array();
		foreach ($fields as $field)
		{
			$update[$field] = rollup_values(isset($by_field[$field]) ? $by_field[$field] : null);
		}
		$update['name_ids']   = isset($taxon_pages[$id]) ? rollup_values($taxon_pages[$id]) : null;
		$update = array_merge($update, isset($taxon_pages[$id])
			? about_fields_for_ids($taxon_pages[$id])
			: array_fill_keys(explode(',', ABOUT_FIELDS), null));
		$updates[$id] = $update;

		if (count($updates) == 200)
		{
			$stats['missing'] += send_updates($elastic, $updates, $dry_run);
			$updates = array();
		}
	}
	foreach ($stale as $id)
	{
		$updates[$id] = array_fill_keys(array_merge($fields, explode(',', ABOUT_FIELDS)), null);
	}
	$stats['missing'] += send_updates($elastic, $updates, $dry_run);

	return $stats;
}

//----------------------------------------------------------------------------------------

$options = getopt('', array('tag', 'classify', 'rollup', 'names', 'slice:', 'limit:', 'dry-run', 'item:'));

// --names is a step of its own; otherwise as before: tag and roll up, unless told
// which; classify and roll up (not when classifying one slice of several)
$do_names    = isset($options['names']);
$do_classify = isset($options['classify']);
$do_tag      = isset($options['tag']) || (!isset($options['rollup']) && !$do_classify && !$do_names);
$do_rollup   = isset($options['rollup']) || (!isset($options['tag']) && !$do_names && !($do_classify && isset($options['slice'])));
$limit     = isset($options['limit']) ? (int)$options['limit'] : 0;
$dry_run   = isset($options['dry-run']);
$itemid    = isset($options['item']) ? (int)$options['item'] : 0;

$slice = null;
if (isset($options['slice']))
{
	if (!preg_match('/^(\d+)\/(\d+)$/', $options['slice'], $m) || $m[1] >= $m[2])
	{
		fwrite(STDERR, "--slice is i/n, e.g. 0/4\n");
		exit(1);
	}
	$slice = array((int)$m[1], (int)$m[2]);
}

$elastic = new ElasticSearch($config['elastic_options']);

// Fields added to index.json since the index was made
if (!$dry_run)
{
	$resp = $elastic->send('PUT', '_mapping', json_encode(array('properties' => array(
		'names'       => array('type' => 'keyword'),
		'new_names'   => array('type' => 'keyword'),
		'annotations' => array('type' => 'object', 'enabled' => false),
		'name_ids'    => array('type' => 'keyword'),
		'about_path'  => array('type' => 'keyword'),
		'about_labels' => array('type' => 'object', 'enabled' => false),
		'about_names' => array('type' => 'keyword', 'normalizer' => 'sort'),
		'usages'      => array('type' => 'object', 'enabled' => false),
	))));
	if ($resp[0] != 200)
	{
		throw new Exception('Could not add to the mapping: ' . json_encode($resp[1]));
	}
}

if ($do_tag)
{
	echo 'Pages: ' . json_encode(tag_pages($elastic, $limit, $dry_run, $slice, $itemid)) . "\n";
}

if ($do_classify)
{
	echo 'Classify: ' . json_encode(classify_pages($elastic, $limit, $dry_run, $slice, $itemid)) . "\n";
}

if ($do_names)
{
	echo 'Names: ' . json_encode(build_names($elastic, $limit, $dry_run)) . "\n";
}

if ($do_rollup)
{
	echo 'Rollup: ' . json_encode(rollup($elastic, $dry_run)) . "\n";
}

?>
