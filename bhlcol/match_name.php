<?php

require_once (dirname(__FILE__) . '/config.inc.php');

//----------------------------------------------------------------------------------------
// One read-only connection to col.db, opened on first use.
function col_pdo()
{
	global $config;

	static $pdo = null;

	if ($pdo === null)
	{
		$pdo = new PDO('sqlite:' . $config['col_db'], null, null, array(PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY));
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
	}

	return $pdo;
}

//----------------------------------------------------------------------------------------
// Retrieve rows as objects, leaving out empty values. Values are bound to the ?
// placeholders in $sql, never pasted into it.
function col_db_get($sql, $params = array())
{
	$stmt = col_pdo()->prepare($sql);
	$stmt->execute($params);

	$data = array();

	while ($row = $stmt->fetch(PDO::FETCH_ASSOC))
	{
		$item = new stdclass;

		foreach ($row as $k => $v)
		{
			if ($v !== null && $v !== '')
			{
				$item->{$k} = $v;
			}
		}

		$data[] = $item;
	}

	return $data;
}

//----------------------------------------------------------------------------------------
// Tidy a name string from text before lookup: trim, collapse runs of whitespace (OCR
// leaves line breaks and double spaces inside names), and turn a lone "x" between
// words into the hybrid sign CoL uses ("Abelia x grandiflora" -> "Abelia × grandiflora").
// Case is left alone; the lookup itself ignores it.
function normalise_name($name)
{
	$name = trim(preg_replace('/\s+/u', ' ', $name));
	$name = preg_replace('/(?<=\S) x (?=\S)/u', ' × ', $name);

	return $name;
}

//----------------------------------------------------------------------------------------
// Match a name string to CoL. Returns one hit per accepted taxon the name can place,
// each with:
//
//   ID          the matched name usage
//   acceptedID  the accepted taxon it places (same as ID if the name is accepted)
//   name        the name as CoL spells it
//   status      accepted, provisionally accepted, synonym, or ambiguous synonym
//   path        JSON array of IDs from the root to acceptedID
//   otherIDs    other usages of the name that place the same taxon (rare; e.g. the
//               same name entered twice with different authorship)
//
// Matching ignores case, so "APUS" finds Apus. Misapplied names are left out unless
// $include_misapplied is true: a misapplied name's parent is the taxon someone wrongly
// used the name for, so a mention of the name in text most likely does not mean that taxon.
function match_name($name, $include_misapplied = false)
{
	$result = array();

	$sql = 'SELECT n.ID, n.acceptedID, n.scientificName, n.status, t.path_json
	FROM nameusage n
	LEFT JOIN taxon_paths t ON t.ID = n.acceptedID
	WHERE n.scientificName = ? COLLATE NOCASE'
	. ($include_misapplied ? '' : " AND n.status <> 'misapplied'")
	// Accepted usages first, so they are the ones kept when several usages place the
	// same taxon.
	. ' ORDER BY (n.ID = n.acceptedID) DESC, n.ID';

	$data = col_db_get($sql, array(normalise_name($name)));

	foreach ($data as $row)
	{
		// Several usages that place the same taxon count once.
		if (isset($result[$row->acceptedID]))
		{
			$result[$row->acceptedID]->otherIDs[] = $row->ID;
			continue;
		}

		$hit = new stdclass;

		$hit->ID         = $row->ID;
		$hit->acceptedID = $row->acceptedID;
		$hit->name       = $row->scientificName;
		$hit->status     = $row->status;
		$hit->path       = isset($row->path_json) ? $row->path_json : null;

		$result[$row->acceptedID] = $hit;
	}

	return array_values($result);
}

//----------------------------------------------------------------------------------------
// test
if (PHP_SAPI == 'cli' && realpath($argv[0]) == __FILE__)
{
	$names = array_slice($argv, 1);

	if (count($names) == 0)
	{
		$names = array('Sheldonia wolkbergensis', 'Morus', 'Apus');
	}

	foreach ($names as $name)
	{
		echo $name . "\n";
		print_r(match_name($name));
	}
}

?>
