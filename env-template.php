<?php

// Copy to env.php (which is in .gitignore) for local settings. On a server set these
// as environment variables instead. Anything left unset falls back to the defaults in
// config.inc.php.

putenv('ELASTIC_URL=http://127.0.0.1:9200');
putenv('ELASTIC_INDEX=bhl');
putenv('ELASTIC_USERNAME=');
putenv('ELASTIC_PASSWORD=');

// Where taxonfinder-php is (for loading names; see tagging.php)
// putenv('TAXONFINDER=/path/to/taxonfinder-php');

// The folder of Catalogue of Life releases (ColDP TSV exports) that bhlcol/import.php
// reads; the release is set in bhlcol/config.inc.php
// putenv('COL_BASEDIR=/path/to/catalogue-of-life-releases');

?>
