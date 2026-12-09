<?php

// import.php
//
// Build col.db from a Catalogue of Life release (the TSV files of a ColDP export),
// keeping only the columns we need for name and classification lookup. The release
// to read is set in config.inc.php.
//
//   php import.php              # every table defined below
//   php import.php taxon_paths  # just those tables (taxon_paths needs nameusage)
//
// Each table is DROPped and rebuilt, so this is destructive for the tables it touches.
// Indexes are created after the data is loaded, which is much faster than loading
// into an indexed table.

if (PHP_SAPI != 'cli')
{
	exit(1);
}

require_once(dirname(__FILE__) . '/config.inc.php');

// What to build, in order. A table loaded from a TSV file gives the source file, a map
// from the column name in the TSV header to the column name in col.db (the CoL names
// without the col: prefix), optional SQL to run once the rows are in ('post'), and the
// indexes to build afterwards. A derived table gives
// instead the SQL that builds it from tables loaded earlier.
$tables = array(
	'nameusage' => array(
		'file'    => 'NameUsage.tsv',
		'columns' => array(
			'col:ID'             => 'ID',
			'col:parentID'       => 'parentID',
			'col:status'         => 'status',
			'col:scientificName' => 'scientificName',
			'col:rank'           => 'rank',
		),
		// SQL run once the rows are loaded, before the indexes are built.
		//
		// acceptedID is the taxon a name places in the current classification: the name
		// itself if it is accepted, otherwise its parentID (for a synonym, ColDP gives the
		// accepted name as the parent). In the 2026-10-16_XR release every synonym's
		// parent is accepted or provisionally accepted, so acceptedID always has a path
		// in taxon_paths.
		'post' => array(
			'ALTER TABLE nameusage ADD COLUMN acceptedID TEXT',
			"UPDATE nameusage SET acceptedID = CASE
				WHEN status IN ('accepted', 'provisionally accepted') THEN ID
				ELSE parentID END",
		),
		'indexes' => array(
			'CREATE UNIQUE INDEX nameusage_ID ON nameusage(ID)',
			'CREATE INDEX nameusage_parentID ON nameusage(parentID)',
			'CREATE INDEX nameusage_acceptedID ON nameusage(acceptedID)',

			// Case-insensitive, for names from headings in capitals or OCR with stray
			// capitals. Query with "scientificName = ? COLLATE NOCASE" to use it. NOCASE
			// folds ASCII only, which is fine: CoL names are ASCII apart from the
			// hybrid sign.
			'CREATE INDEX nameusage_scientificName_nocase ON nameusage(scientificName COLLATE NOCASE)',
		),
	),

	// The path from the root to each accepted taxon, as a JSON array of IDs ending
	// with the taxon itself, e.g. ["CS5HF", ..., "7PGPT", "4X4BN"]. IDs rather than
	// names, so homonyms in different parts of the tree stay distinct.
	//
	// Synonyms get no path: their parentID is their accepted name, not a parent
	// taxon, so the walk down the tree follows only accepted names. In the
	// 2026-10-16_XR release no accepted taxon has a synonym as its parent, so
	// this filter cuts nothing off.
	'taxon_paths' => array(
		'sql' => array(
			'DROP TABLE IF EXISTS taxon_paths',
			'CREATE TABLE taxon_paths (ID TEXT PRIMARY KEY, path_json TEXT NOT NULL)',
			"INSERT INTO taxon_paths (ID, path_json)
			WITH RECURSIVE down(ID, path_json) AS (
				SELECT ID, json_array(ID)
				FROM nameusage
				WHERE parentID IS NULL
				AND status IN ('accepted', 'provisionally accepted')
				UNION ALL
				SELECT c.ID, json_insert(down.path_json, '$[#]', c.ID)
				FROM nameusage c
				JOIN down ON c.parentID = down.ID
				WHERE c.status IN ('accepted', 'provisionally accepted')
			)
			SELECT ID, path_json FROM down",
		),
		'indexes' => array(),
	),
);

//----------------------------------------------------------------------------------------
// Load the named columns of a TSV file into a freshly created table.
function import_tsv_columns($pdo, $path, $table, $columns, $batch = 50000)
{
	$handle = @fopen($path, 'r');

	if ($handle === false)
	{
		throw new Exception('Cannot open ' . $path);
	}

	$line = fgets($handle);

	if ($line === false)
	{
		throw new Exception('Empty file: ' . $path);
	}

	$line   = preg_replace('/^\xEF\xBB\xBF/', '', $line);
	$header = explode("\t", rtrim($line, "\r\n"));
	$count  = count($header);

	// Find where each wanted column sits in this file. Looking columns up by name
	// rather than position means a release that adds or reorders columns still loads.
	$positions = array();

	foreach ($columns as $source => $target)
	{
		$pos = array_search($source, $header, true);

		if ($pos === false)
		{
			throw new Exception('Column ' . $source . ' not found in ' . $path);
		}

		$positions[$target] = $pos;
	}

	$targets = array_keys($positions);

	// CoL identifiers are short alphanumeric strings, so everything is TEXT.
	$defs = array();
	foreach ($targets as $name)
	{
		$defs[] = '"' . $name . '" TEXT';
	}

	$pdo->exec('DROP TABLE IF EXISTS "' . $table . '"');
	$pdo->exec('CREATE TABLE "' . $table . '" (' . join(', ', $defs) . ')');

	$stmt = $pdo->prepare('INSERT INTO "' . $table . '" ("' . join('", "', $targets) . '") VALUES ('
		. join(', ', array_fill(0, count($targets), '?')) . ')');

	$rows    = 0;
	$skipped = 0;

	$pdo->beginTransaction();

	while (($line = fgets($handle)) !== false)
	{
		$line = rtrim($line, "\r\n");

		if ($line === '')
		{
			continue;
		}

		$values = explode("\t", $line);

		// A row that does not match the header is a parse problem; count it rather
		// than load values into the wrong columns.
		if (count($values) !== $count)
		{
			$skipped++;
			continue;
		}

		$row = array();
		foreach ($positions as $pos)
		{
			$row[] = ($values[$pos] === '') ? null : $values[$pos];
		}

		$stmt->execute($row);
		$rows++;

		if (($rows % $batch) === 0)
		{
			$pdo->commit();
			$pdo->beginTransaction();

			fwrite(STDERR, '  ' . $table . ': ' . number_format($rows) . " rows\r");
		}
	}

	$pdo->commit();
	fclose($handle);

	return array('inserted_rows' => $rows, 'skipped_rows' => $skipped);
}

//----------------------------------------------------------------------------------------

// Restrict to the tables named on the command line, if any.
if (count($argv) > 1)
{
	$wanted  = array_slice($argv, 1);
	$unknown = array_diff($wanted, array_keys($tables));

	if (count($unknown) > 0)
	{
		fwrite(STDERR, "Unknown table(s): " . join(', ', $unknown) . "\n");
		exit(1);
	}

	$tables = array_intersect_key($tables, array_flip($wanted));
}

if (!is_dir($config['col_dir']))
{
	fwrite(STDERR, "No CoL release at " . $config['col_dir'] . " (see config.inc.php)\n");
	exit(1);
}

fwrite(STDERR, "Importing from " . $config['col_dir'] . "\n");

$pdo = new PDO('sqlite:' . $config['col_db']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Speed over durability: a crash is fixed by re-running the import.
$pdo->exec('PRAGMA journal_mode = OFF');
$pdo->exec('PRAGMA synchronous = OFF');
$pdo->exec('PRAGMA temp_store = MEMORY');
$pdo->exec('PRAGMA cache_size = -1000000'); // ~1 GB, helps the index builds

foreach ($tables as $table => $def)
{
	$started = microtime(true);

	if (isset($def['sql']))
	{
		foreach ($def['sql'] as $sql)
		{
			$pdo->exec($sql);
		}

		fwrite(STDERR, '  ' . $table . ': ' . number_format($pdo->query('SELECT COUNT(*) FROM "' . $table . '"')->fetchColumn())
			. ' rows in ' . round(microtime(true) - $started) . "s\n");
	}
	else
	{
		$result = import_tsv_columns($pdo, $config['col_dir'] . '/' . $def['file'], $table, $def['columns']);

		fwrite(STDERR, '  ' . $table . ': ' . number_format($result['inserted_rows']) . ' rows'
			. ($result['skipped_rows'] > 0 ? ', ' . number_format($result['skipped_rows']) . ' SKIPPED (column count mismatch)' : '')
			. ' in ' . round(microtime(true) - $started) . "s\n");

		if (isset($def['post']))
		{
			$started = microtime(true);

			foreach ($def['post'] as $sql)
			{
				$pdo->exec($sql);
			}

			fwrite(STDERR, '    post-load SQL (' . round(microtime(true) - $started) . "s)\n");
		}
	}

	foreach ($def['indexes'] as $sql)
	{
		$started = microtime(true);
		$pdo->exec($sql);
		fwrite(STDERR, '    ' . $sql . ' (' . round(microtime(true) - $started) . "s)\n");
	}
}

// Record which release this database was built from.
$pdo->exec('CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT)');
$stmt = $pdo->prepare('REPLACE INTO meta (key, value) VALUES (?, ?)');
$stmt->execute(array('release', $col_release));
$stmt->execute(array('imported', date('c')));

$pdo->exec('ANALYZE');

?>
