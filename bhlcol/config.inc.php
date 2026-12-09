<?php

// config.inc.php
//
// Settings for the Catalogue of Life subset in col.db, which the indexing pipeline uses
// (import.php builds it; classify.php reads it). The website does not need it.

// Local settings (COL_BASEDIR), as for the rest of the repository
if (file_exists(dirname(dirname(__FILE__)) . '/env.php'))
{
	include_once dirname(dirname(__FILE__)) . '/env.php';
}

// The CoL release (ColDP export, TSV files) to import from. Change this when
// loading a new release, then re-run import.php, then load-annotations.php --classify.
$col_release = '2026-10-16_XR';

// The folder holding releases: COL_BASEDIR (in env.php), or else this default
$col_basedir = getenv('COL_BASEDIR') ? getenv('COL_BASEDIR')
	: (getenv('HOME') ? getenv('HOME') : '') . '/Development/catalogue-of-life-rdf';

$config['col_dir'] = $col_basedir . '/' . $col_release;
$config['col_release'] = $col_release;

// The database this folder builds and queries.
$config['col_db'] = dirname(__FILE__) . '/col.db';

?>
