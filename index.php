<?php

error_reporting(E_ALL);

require_once (dirname(__FILE__) . '/config.inc.php');
require_once (dirname(__FILE__) . '/search.php');
require_once (dirname(__FILE__) . '/records.php');
require_once (dirname(__FILE__) . '/manifest.php');
require_once (dirname(__FILE__) . '/html.php');


// php -S localhost:4000

//----------------------------------------------------------------------------------------
// Tabs for the kinds of search (those marked as tabs); each re-runs the same query.
function display_tabs($q, $type)
{
	echo '<ul class="tabs">';
	foreach (search_types() as $key => $search_type)
	{
		if (!$search_type['tab'])
		{
			continue;
		}

		$params = array('q' => $q);
		if ($key != 'all')
		{
			$params['type'] = $key;
		}

		echo '<li' . ($key == $type ? ' class="active"' : '') . '>';
		echo '<a href="?' . htmlspecialchars(http_build_query($params)) . '">' . htmlspecialchars($search_type['label']) . '</a>';
		echo '</li>';
	}
	echo '</ul>';
}

//----------------------------------------------------------------------------------------
// Home page, or badness happened
function default_display($error_msg = '')
{
	global $config;

	$title = $config['site_name'];

	display_html_start($title);
	display_navbar('');
	display_main_start();

	if ($error_msg != '')
	{
		echo '<div><strong>Error!</strong> ' . $error_msg . '</div>';
	}
	else
	{
		echo '<div class="home">';
		echo '<h1>BHL in Elastic</h1>';
		echo '<p class="home-intro">An interface to the Biodiversity Heritage Library, built on one
		Elasticsearch index of the titles, volumes, articles and pages in
		<a href="https://iphylo.org/bhl-light">BHL-Light</a>, a subset of BHL.</p>';

		echo '<h2 class="home-heading">Things to try</h2>';
		echo '<div class="home-cards">';
		foreach (home_cards() as $card)
		{
			display_home_card($card);
		}
		echo '</div>';

		echo '<h2 class="home-heading">Coming later</h2>';
		echo '<div class="home-cards home-cards-planned">';
		foreach (home_planned() as $card)
		{
			display_home_card($card);
		}
		echo '</div>';
		echo '</div>';
	}

	display_main_end();
	display_html_end();
}

//----------------------------------------------------------------------------------------
// What the home page shows off, each with a picture (part of a BHL page image: which
// part, as a CSS position, and how far to zoom in on it) and examples to try
function home_cards()
{
	global $config;

	$image = function ($barcode, $seq) use ($config) {
		return $config['bhl_images'] . '/web/' . $barcode . '/' . $barcode . '_' . sprintf('%04d', $seq) . '_large.webp';
	};

	$part = 'https://www.biodiversitylibrary.org/part/431953';

	return array(
		array(
			'title'    => 'Search the text',
			'href'     => '?q=' . urlencode('Gulella davisae'),
			'image'    => $image('europeanjournal236muse', 5),
			'position' => '0% 22%',
			'zoom'     => 1.6,
			'text'     => 'Search the text of every page. Results are grouped by article or volume, with the best pages and the words that matched.',
			'examples' => array(
				'Gulella davisae'  => '?q=' . urlencode('Gulella davisae'),
				'mist-belt forest' => '?q=' . urlencode('mist-belt forest'),
				'Syntomidae'       => '?q=Syntomidae',
			),
		),
		array(
			'title'    => 'Browse titles',
			'href'     => '?type=titles',
			'image'    => $image('catalogueoflepid01hamp', 7),
			'position' => '50% 20%',
			'zoom'     => 1.25,
			'text'     => 'Journals, series and books, with their covers, filtered by subject, decade, language and more.',
			'examples' => array(
				'All titles'                     => '?type=titles',
				'European Journal of Taxonomy'   => '?title=144642',
				'Catalogue of the Lepidoptera Phalænæ' => '?title=9243',
			),
		),
		array(
			'title'    => 'See what is in a volume',
			'href'     => '?item=61794',
			'image'    => $image('ser8annalsmagazi09londuoft', 723),
			'position' => '50% 22%',
			'zoom'     => 1.1,
			'text'     => 'A volume\'s articles, and which of its pages each one covers, so you can see what is there at a glance.',
			'examples' => array(
				'Annals and Magazine of Natural History, 1912' => '?item=61794',
				'European Journal of Taxonomy no. 236'          => '?item=262715',
			),
		),
		array(
			'title'    => 'Read an article',
			'href'     => '?part=431953',
			'image'    => $image('europeanjournal236muse', 8),
			'position' => '50% 52%',
			'zoom'     => 1.5,
			'text'     => 'A page viewer that loads fast and lets you select and copy the text. Search inside an article or volume and see the hits on the page.',
			'examples' => array(
				'New narrow-range endemic land snails' => '?part=431953',
				'Search inside it for “Gulella”'        => viewer_url(manifest_path($part), '', 'Gulella'),
			),
		),
		array(
			'title'    => 'Match citations',
			'href'     => 'match.php',
			'image'    => $image('europeanjournal236muse', 27),
			'position' => '0% 80%',
			'zoom'     => 1.7,
			'text'     => 'Paste a list of references and find the articles they cite. Also a reconciliation service for tools such as OpenRefine.',
			'examples' => array(
				'Match citations' => 'match.php',
			),
		),
		array(
			'title'    => 'Map',
			'href'     => 'index.php?map=1',
			'image'    => $image('europeanjournal236muse', 15),
			'position' => '50% 40%',
			'zoom'     => 1.4,
			'text'     => 'Latitudes and longitudes found in the text, on a map, to find what has been written about a place, or where something has been found.',
			'examples' => array(
				'Southern Africa'       => 'index.php?map=1#5/-26.0000/28.0000',
				'Gulella (land snails)' => 'index.php?map=1&q=Gulella#5/-26.0000/30.0000',
				'New Caledonia'         => 'index.php?map=1#7/-21.3000/165.5000',
			),
		),
	);
}

//----------------------------------------------------------------------------------------
// Things we plan to add, for the home page
function home_planned()
{
	return array(
		array('title' => 'Browse by taxon', 'text' => 'Taxonomic names found in the text, arranged in their classification.'),
		array('title' => 'Timeline', 'text' => 'When a name or topic appears in the literature, year by year.'),
		array('title' => 'Search images', 'text' => 'Find plates and figures, not just text.'),
	);
}

//----------------------------------------------------------------------------------------
// One card on the home page (see home_cards()); a card with no href is a plan
function display_home_card($card)
{
	$planned = !isset($card['href']);

	echo '<article class="home-card' . ($planned ? ' home-card-planned' : '') . '">';

	if (isset($card['image']))
	{
		echo '<a class="home-card-image" href="' . htmlspecialchars($card['href']) . '" tabindex="-1" aria-hidden="true">';
		$position = htmlspecialchars($card['position']);
		echo '<img loading="lazy" src="' . htmlspecialchars($card['image']) . '" alt=""'
			. ' style="object-position: ' . $position . '; transform-origin: ' . $position
			. '; transform: scale(' . (float)$card['zoom'] . ')">';
		echo '</a>';
	}

	echo '<div class="home-card-body">';
	echo '<h3>' . ($planned ? htmlspecialchars($card['title'])
		: '<a href="' . htmlspecialchars($card['href']) . '">' . htmlspecialchars($card['title']) . '</a>') . '</h3>';
	echo '<p>' . htmlspecialchars($card['text']) . '</p>';

	if (isset($card['examples']))
	{
		echo '<ul class="home-card-examples">';
		foreach ($card['examples'] as $label => $href)
		{
			echo '<li><a href="' . htmlspecialchars($href) . '">' . htmlspecialchars($label) . '</a></li>';
		}
		echo '</ul>';
	}

	echo '</div>';
	echo '</article>';
}


//----------------------------------------------------------------------------------------
// "v. 16" for a bare number; item.VolumeInfo is already free text such as
// "v.20 (1910-1911)"
function format_volume($volume)
{
	return (preg_match('/^\d/', $volume) ? 'v. ' : '') . $volume;
}

//----------------------------------------------------------------------------------------
// Our page for a BHL title, item or part URI, or null for anything else.
function local_page_url($id)
{
	if (preg_match('/^https:\/\/www.biodiversitylibrary.org\/bibliography\/(\d+)$/', $id, $m))
	{
		return '?title=' . $m[1];
	}
	if (preg_match('/^https:\/\/www.biodiversitylibrary.org\/item\/(\d+)$/', $id, $m))
	{
		return '?item=' . $m[1];
	}
	if (preg_match('/^https:\/\/www.biodiversitylibrary.org\/part\/(\d+)$/', $id, $m))
	{
		return '?part=' . $m[1];
	}
	return null;
}

//----------------------------------------------------------------------------------------
// Labels as HTML, joined by " · ". Each label is array(text, link or null).
function display_labels($labels)
{
	$html = array();
	foreach ($labels as $label)
	{
		$text = htmlspecialchars($label[0]);
		$html[] = $label[1] ? '<a href="' . htmlspecialchars($label[1]) . '">' . $text . '</a>' : $text;
	}
	return implode(' · ', $html);
}

//----------------------------------------------------------------------------------------
// Names of a work's container(s), with volume and issue, walking up isPartOf, e.g.
// array(array('Fieldiana. Botany', null), array('v. 16', null)); BHL titles link to
// their title page. A container may be one object or a list.
function container_labels($work)
{
	$labels = array();

	if (!isset($work->isPartOf))
	{
		return $labels;
	}

	$containers = is_array($work->isPartOf) ? $work->isPartOf : array($work->isPartOf);

	foreach ($containers as $container)
	{
		// Outer containers first: journal, then volume, then issue
		$labels = array_merge($labels, container_labels($container));

		if (isset($container->name))
		{
			$labels[] = array($container->name, isset($container->id) ? local_page_url($container->id) : null);
		}
		if (isset($container->volumeNumber)) { $labels[] = array(format_volume($container->volumeNumber), null); }
		if (isset($container->issueNumber))  { $labels[] = array('no. ' . $container->issueNumber, null); }
	}

	return $labels;
}

//----------------------------------------------------------------------------------------
// One matching page within a result: small thumbnail, page label, highlighted text.
// $manifest is the manifest of the page's article or volume, to open the page viewer at
// this page, searching inside for $q, or '' to link to BHL.
function display_result_page($page, $manifest = '', $q = '')
{
	$href = $manifest != '' ? viewer_url($manifest, $page->id, $q) : $page->id;

	echo '<div class="page-hit">';

	echo '<a class="page-thumbnail" href="' . htmlspecialchars($href) . '">';
	if (isset($page->thumbnailUrl))
	{
		echo '<img loading="lazy" src="' . htmlspecialchars($page->thumbnailUrl) . '" alt="">';
	}
	echo '</a>';

	echo '<div class="page-body">';
	echo '<a class="page-name" href="' . htmlspecialchars($href) . '">'
		. htmlspecialchars(isset($page->name) ? $page->name : $page->id) . '</a>';

	// The highlighter has already HTML-escaped the OCR text (see page_to_jsonld() in search.php)
	if (isset($page->text))
	{
		echo '<p class="hit-snippets">… ' . implode(' … ', $page->text) . ' …</p>';
	}

	echo '</div>';
	echo '</div>';
}

//----------------------------------------------------------------------------------------
// One result: an article (or a volume, for pages not in an article), then its best
// pages. $readable is the set of articles we can show in the page viewer (see
// works_with_manifests() in manifest.php); their matching pages open there too, with
// the search $q run inside them.
// What a work is about taxonomically (see about_taxa_jsonld() in search.php): each
// lineage as a line of links from the top down, each step going to that taxon in the
// taxon browser. Empty if there is none.
function about_lineages_html($work)
{
	$lines = array();

	foreach (isset($work->about) ? $work->about : array() as $taxon)
	{
		// New names are in about too, without a path
		if (!isset($taxon->identifier))
		{
			continue;
		}

		$lineage = array();
		for ($t = $taxon; $t; $t = isset($t->parentTaxon) ? $t->parentTaxon : null)
		{
			array_unshift($lineage, '<a href="' . htmlspecialchars(taxa_url($t->identifier)) . '"'
				. (isset($t->taxonRank) ? ' title="' . htmlspecialchars($t->taxonRank) . '"' : '') . '>'
				. display_taxon_name((object)array('name' => $t->name, 'taxonRank' => isset($t->taxonRank) ? $t->taxonRank : ''), false) . '</a>');
		}

		$lines[] = '<p class="taxon-path">' . implode(' <span aria-hidden="true">›</span> ', $lineage) . '</p>';
	}

	return implode('', $lines);
}

//----------------------------------------------------------------------------------------
function display_result($work, $readable = array(), $q = '')
{
	$heading = isset($work->name) ? $work->name : $work->id;

	// Titles and items link to our pages, articles to the page viewer if we can show
	// them, everything else to BHL
	if (local_page_url($work->id))
	{
		$href = local_page_url($work->id);
	}
	elseif (isset($readable[$work->id]))
	{
		$href = viewer_url(manifest_path($work->id), '', isset($work->itemListElement) ? $q : '');
	}
	else
	{
		$href = $work->id;
	}

	$meta = container_labels($work);
	if ($work->type == 'Periodical' || $work->type == 'Book')
	{
		$meta[] = array($work->type == 'Periodical' ? 'Journal or serial' : 'Book', null);
	}
	if (isset($work->startDate))
	{
		$end = isset($work->endDate) ? $work->endDate : $work->startDate;
		$meta[] = array($work->startDate == $end ? $work->startDate : $work->startDate . '–' . $end, null);
	}
	if (isset($work->volumeNumber))  { $meta[] = array(format_volume($work->volumeNumber), null); }
	if (isset($work->datePublished)) { $meta[] = array($work->datePublished, null); }
	if (isset($work->pagination))    { $meta[] = array('pp. ' . $work->pagination, null); }
	if (isset($work->inLanguage))    { $meta[] = array(language_name($work->inLanguage), null); }

	// A monograph catalogued as a part often has the same name as its title
	$meta = array_filter($meta, function ($label) use ($heading) { return $label[0] != $heading; });

	// Without matching pages (article search) the work's own thumbnail goes beside it
	$thumbnail = !isset($work->itemListElement) && isset($work->thumbnailUrl);

	echo '<div class="group' . ($thumbnail ? ' group-with-thumbnail' : '') . '">';

	if ($thumbnail)
	{
		echo '<a class="page-thumbnail" href="' . htmlspecialchars($href) . '">';
		echo '<img loading="lazy" src="' . htmlspecialchars($work->thumbnailUrl) . '" alt="">';
		echo '</a>';
		echo '<div class="page-body">';
	}

	echo '<h2><a href="' . htmlspecialchars($href) . '">' . htmlspecialchars($heading) . '</a></h2>';

	if (isset($work->author))
	{
		$names = array();
		foreach ($work->author as $author)
		{
			$names[] = $author->name;
		}
		echo '<p class="group-authors">' . htmlspecialchars(implode('; ', $names)) . '</p>';
	}

	echo '<p class="hit-meta">' . display_labels($meta) . '</p>';

	echo about_lineages_html($work);

	// sameAs is one URL for an article, a list for a title
	$same_as = isset($work->sameAs) ? (array)$work->sameAs : array();
	foreach ($same_as as $url)
	{
		if (preg_match('/^https:\/\/doi.org\/(.*)$/', $url, $m))
		{
			echo '<p class="hit-meta">doi:<a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($m[1]) . '</a></p>';
		}
	}

	// From a text search the work is also a list of its matching pages, best first
	if (isset($work->itemListElement))
	{
		foreach ($work->itemListElement as $element)
		{
			display_result_page($element->item, isset($readable[$work->id]) ? manifest_path($work->id) : '', $q);
		}

		$more = $work->numberOfItems - count($work->itemListElement);
		if ($more > 0)
		{
			echo '<p class="group-more">+ ' . number_format($more) . ' more matching page' . ($more == 1 ? '' : 's') . '</p>';
		}
	}

	if ($thumbnail)
	{
		echo '</div>';
	}

	echo '</div>';
}

//----------------------------------------------------------------------------------------
// Previous/next links
function display_pager($q, $type, $from, $size, $total)
{
	$params = array('q' => $q);
	if ($type != 'all')
	{
		$params['type'] = $type;
	}

	echo '<div class="pager">';

	echo '<span>';
	if ($from > 0)
	{
		echo '<a href="?' . htmlspecialchars(http_build_query($params + array('from' => max(0, $from - $size)))) . '">← Previous</a>';
	}
	echo '</span>';

	echo '<span>';
	if ($from + $size < $total)
	{
		echo '<a href="?' . htmlspecialchars(http_build_query($params + array('from' => $from + $size))) . '">Next →</a>';
	}
	echo '</span>';

	echo '</div>';
}

//----------------------------------------------------------------------------------------
// Search results, rendered from the same JSON-LD that api.php returns, which is also
// embedded in the page.
function display_search($q, $type = 'all', $from = 0)
{
	global $config;

	$size = 20;

	$error = '';
	$list  = null;

	try
	{
		// Round trip through JSON so the page renders exactly what the API returns
		$list = json_decode(json_encode(run_search($type, $q, $from, $size)));
	}
	catch (Exception $e)
	{
		$error = $e->getMessage();
	}

	display_html_start($q . ' - ' . $config['site_name'], $list);
	display_navbar($q, $type);
	display_main_start();

	echo '<div class="results">';

	display_tabs($q, $type);

	if ($error != '')
	{
		echo '<div class="error">' . htmlspecialchars($error) . '</div>';
	}
	else
	{
		$count = count($list->itemListElement);

		$types = search_types();
		echo '<p class="results-summary">' . number_format($list->numberOfItems) . ' ' . $types[$type][$list->numberOfItems == 1 ? 'one' : 'noun'];
		if ($count > 0)
		{
			echo ', showing ' . number_format($from + 1) . '–' . number_format($from + $count);
		}
		echo ' · <a href="api.php?' . htmlspecialchars(http_build_query(array('q' => $q, 'type' => $type, 'from' => $from))) . '">JSON-LD</a></p>';

		$ids = array();
		foreach ($list->itemListElement as $element)
		{
			$ids[] = $element->item->id;
		}
		$readable = works_with_manifests($ids);

		foreach ($list->itemListElement as $element)
		{
			display_result($element->item, $readable, $type == 'all' ? $q : '');
		}

		display_pager($q, $type, $from, $size, $list->numberOfItems);
	}

	echo '</div>';

	display_main_end();
	display_html_end();
}

//----------------------------------------------------------------------------------------
// Decades as a small histogram whose bars link to that decade (or, for the decade
// chosen, back to all of them). Decades with no titles are empty gaps.
function display_decade_facet($facet, $selected, $q, $filters)
{
	$counts = array();
	$urls   = array();
	foreach ($facet->itemListElement as $subset)
	{
		$counts[(int)$subset->identifier] = $subset->numberOfItems;
		$urls[(int)$subset->identifier]   = $subset->url;
	}

	if (count($counts) == 0)
	{
		return;
	}

	$first = min(array_keys($counts));
	$last  = max(array_keys($counts));
	$most  = max($counts);
	$span  = ($last - $first) / 10 + 1;

	echo '<h3>' . htmlspecialchars($facet->name) . '</h3>';
	echo '<div class="histogram facet-histogram">';
	echo '<div class="histogram-bars">';
	for ($decade = $first; $decade <= $last; $decade += 10)
	{
		$count = isset($counts[$decade]) ? $counts[$decade] : 0;
		$label = $decade . 's: ' . number_format($count) . ' title' . ($count == 1 ? '' : 's');

		if ($count == 0)
		{
			echo '<span class="histogram-year" data-label="' . $label . '"></span>';
			continue;
		}

		$is_selected = $selected !== null && (int)$selected == $decade;
		$href = $is_selected ? titles_url($q, array_diff_key($filters, array('decade' => 1))) : $urls[$decade];

		echo '<a class="histogram-year' . ($is_selected ? ' selected' : '') . '" href="' . htmlspecialchars($href) . '" data-label="' . $label . '" title="' . $label . '">';
		echo '<span class="histogram-bar" style="height:' . round(100 * $count / $most) . '%"></span>';
		echo '</a>';
	}
	echo '</div>';

	// Labels at the first decade, the last, and each half century in between
	echo '<div class="histogram-axis">';
	$labels = array($first);
	for ($decade = $first + 10; $decade < $last; $decade += 10)
	{
		if ($decade % 50 == 0 && $decade - $first >= 30 && $last - $decade >= 30)
		{
			$labels[] = $decade;
		}
	}
	if ($last != $first)
	{
		$labels[] = $last;
	}
	foreach ($labels as $decade)
	{
		$left = 100 * (($decade - $first) / 10 + 0.5) / $span;
		echo '<span style="left:' . round($left, 2) . '%">' . $decade . 's</span>';
	}
	echo '</div>';
	echo '</div>';
}

//----------------------------------------------------------------------------------------
// One facet as a list of values with counts. The value chosen links back to all values.
function display_facet($facet, $selected, $q, $filters)
{
	if (count($facet->itemListElement) == 0)
	{
		return;
	}

	echo '<h3>' . htmlspecialchars($facet->name) . '</h3>';
	echo '<ul class="facet">';
	foreach ($facet->itemListElement as $subset)
	{
		$is_selected = $selected !== null && (string)$selected == $subset->identifier;
		$href = $is_selected ? titles_url($q, array_diff_key($filters, array($facet->identifier => 1))) : $subset->url;

		echo '<li' . ($is_selected ? ' class="selected"' : '') . '>';
		echo '<a href="' . htmlspecialchars($href) . '" title="' . htmlspecialchars($subset->name) . '">';
		echo '<span class="facet-name">' . htmlspecialchars($subset->name) . '</span>';
		echo '<span class="facet-count">' . ($is_selected ? '✕' : number_format($subset->numberOfItems)) . '</span>';
		echo '</a>';
		echo '</li>';
	}
	echo '</ul>';
}

//----------------------------------------------------------------------------------------
// Title tiles: cover and name, linking to the title page, then a "Load more" tile if
// there are more titles.
function display_title_tiles($list, $q, $filters, $from, $size)
{
	foreach ($list->itemListElement as $element)
	{
		$title = $element->item;
		$href  = local_page_url($title->id);
		$name  = isset($title->name) ? $title->name : $title->id;

		$years = '';
		if (isset($title->startDate))
		{
			$end = isset($title->endDate) ? $title->endDate : $title->startDate;
			$years = $title->startDate == $end ? $title->startDate : $title->startDate . '–' . $end;
		}
		elseif (isset($title->datePublished))
		{
			$years = $title->datePublished;
		}

		echo '<div class="page-hit">';
		echo '<a class="page-thumbnail" href="' . htmlspecialchars($href) . '">';
		if (isset($title->thumbnailUrl))
		{
			echo '<img loading="lazy" src="' . htmlspecialchars($title->thumbnailUrl) . '" alt="">';
		}
		echo '</a>';
		echo '<div class="page-body">';
		echo '<a class="page-name" href="' . htmlspecialchars($href) . '">' . htmlspecialchars($name) . '</a>';
		if ($years != '')
		{
			echo '<p class="tile-meta">' . htmlspecialchars($years) . '</p>';
		}
		echo '</div>';
		echo '</div>';
	}

	if ($from + $size < $list->numberOfItems)
	{
		$next = titles_url($q, $filters) . '&from=' . ($from + $size);
		echo '<a class="load-more" href="' . htmlspecialchars($next) . '">Load more</a>';
	}
}

//----------------------------------------------------------------------------------------
// Browse titles: facets down the side (decade, kind, language, library, subject) and a
// text filter, with a grid of titles in order of name. Choosing a facet value is a link,
// so every view can be bookmarked; with JavaScript the text filter updates the list as
// you type, and "Load more" adds the next titles to the grid. Rendered from the same
// JSON-LD that api.php returns.
function display_titles($q, $filters, $from = 0)
{
	global $config;

	$size = 48;

	$error = '';
	$list  = null;

	try
	{
		$list = json_decode(json_encode(search_titles($q, $from, $size, $filters)));
	}
	catch (Exception $e)
	{
		$error = $e->getMessage();
	}

	display_html_start(($q != '' ? $q . ' - ' : '') . 'Titles - ' . $config['site_name'], $list);
	display_navbar('');
	display_main_start();

	echo '<div class="browser">';

	if ($error != '')
	{
		echo '<div class="error">' . htmlspecialchars($error) . '</div>';
	}
	else
	{
		echo '<div class="browser-columns">';

		// Facets, with the text filter, which keeps the facets chosen
		echo '<aside class="facets" id="facets">';
		echo '<form id="title-filter" method="get" action="index.php">';
		echo '<input type="hidden" name="type" value="titles">';
		foreach ($filters as $key => $value)
		{
			echo '<input type="hidden" name="' . htmlspecialchars($key) . '" value="' . htmlspecialchars($value) . '">';
		}
		echo '<input class="facet-filter" type="search" name="q" placeholder="Filter titles, e.g. zoology" value="' . htmlspecialchars($q) . '" autocomplete="off">';
		echo '</form>';

		// On a phone the facets fold away under "Refine", so the titles come first
		echo '<details class="facet-details" id="facet-details" open><summary>Refine</summary>';
		echo '<div id="facet-lists">';
		foreach ($list->hasPart as $facet)
		{
			$selected = isset($filters[$facet->identifier]) ? $filters[$facet->identifier] : null;
			if ($facet->identifier == 'decade')
			{
				display_decade_facet($facet, $selected, $q, $filters);
			}
			else
			{
				display_facet($facet, $selected, $q, $filters);
			}
		}
		echo '</div>';
		echo '</details>';
		echo '</aside>';

		echo '<section class="browser-results" id="browser-results">';

		// What is shown, with each choice removable
		$n = $list->numberOfItems;
		echo '<p class="results-summary">' . number_format($n) . ' title' . ($n == 1 ? '' : 's');
		$labels = array();
		if ($q != '')
		{
			$labels[] = '“' . htmlspecialchars($q) . '” <a href="' . htmlspecialchars(titles_url('', $filters)) . '" title="Remove">✕</a>';
		}
		foreach ($list->hasPart as $facet)
		{
			if (isset($filters[$facet->identifier]))
			{
				$value = facet_value_label($facet->identifier, $filters[$facet->identifier]);
				$labels[] = htmlspecialchars($value) . ' <a href="' . htmlspecialchars(titles_url($q, array_diff_key($filters, array($facet->identifier => 1)))) . '" title="Remove">✕</a>';
			}
		}
		if (count($labels) > 0)
		{
			echo ' · ' . implode(' · ', $labels);
		}
		$api = 'api.php' . substr(titles_url($q, $filters), strlen($config['web_root']));
		echo ' · <a href="' . htmlspecialchars($api . ($from > 0 ? '&from=' . $from : '')) . '">JSON-LD</a></p>';

		if ($n == 0)
		{
			echo '<p>No titles match. Remove a choice above, or try other words.</p>';
		}

		echo '<div class="items items-grid title-grid" id="title-grid">';
		display_title_tiles($list, $q, $filters, $from, $size);
		echo '</div>';

		echo '</section>';
		echo '</div>';
	}

	echo '</div>';

	display_main_end();

	// The text filter reloads the facets and results after a pause in typing, and "Load
	// more" appends the next titles; both fetch this page and take parts of it.
	echo '<script>
	(function () {
		function get(url, then) {
			fetch(url).then(function (r) { return r.text(); }).then(function (html) {
				then(new DOMParser().parseFromString(html, "text/html"));
			});
		}

		var details = document.getElementById("facet-details");
		if (details && window.matchMedia("(max-width: 700px)").matches) {
			details.open = false;
		}

		var form = document.getElementById("title-filter");
		if (form) {
			var timer = null;
			var latest = "";
			form.q.addEventListener("input", function () {
				clearTimeout(timer);
				timer = setTimeout(function () {
					var url = "?" + new URLSearchParams(new FormData(form)).toString();
					latest = url;
					get(url, function (doc) {
						if (url != latest) { return; }
						document.getElementById("facet-lists").replaceWith(doc.getElementById("facet-lists"));
						document.getElementById("browser-results").replaceWith(doc.getElementById("browser-results"));
						history.replaceState(null, "", url);
					});
				}, 400);
			});
		}

		document.addEventListener("click", function (event) {
			var more = event.target.closest(".load-more");
			if (!more) { return; }
			event.preventDefault();
			more.textContent = "Loading…";
			get(more.getAttribute("href"), function (doc) {
				var grid = doc.getElementById("title-grid");
				while (grid.firstChild) {
					more.parentNode.insertBefore(grid.firstChild, more);
				}
				more.remove();
			});
		});
	})();
	</script>';

	display_html_end();
}

//----------------------------------------------------------------------------------------
// One row of the summary table, if there is a value; $html is already HTML.
function display_summary_row($label, $html)
{
	if ($html != '')
	{
		echo '<dt>' . htmlspecialchars($label) . '</dt><dd>' . $html . '</dd>';
	}
}

//----------------------------------------------------------------------------------------
// How often each value occurs, most frequent first, with bars.
function display_counts($heading, $values)
{
	if (count($values) == 0)
	{
		return;
	}

	$counts = array_count_values($values);
	arsort($counts);
	$most = max($counts);

	echo '<h2>' . htmlspecialchars($heading) . '</h2>';
	echo '<table class="counts">';
	foreach ($counts as $value => $count)
	{
		echo '<tr><td>' . htmlspecialchars($value) . '</td>';
		echo '<td class="count">' . number_format($count) . '</td>';
		echo '<td class="bar-cell"><span class="bar" style="width:' . round(100 * $count / $most) . '%"></span></td></tr>';
	}
	echo '</table>';
}

//----------------------------------------------------------------------------------------
// Items per year (each counted in its first year), as bars from the first year to the
// last, empty years included so gaps in a run show. Hovering a bar gives its count.
function display_year_histogram($items)
{
	$counts = array();
	foreach ($items as $item)
	{
		if (isset($item->datePublished))
		{
			$year = (int)$item->datePublished;
			$counts[$year] = isset($counts[$year]) ? $counts[$year] + 1 : 1;
		}
	}

	if (count($counts) == 0)
	{
		return;
	}

	$first = min(array_keys($counts));
	$last  = max(array_keys($counts));
	$most  = max($counts);
	$span  = $last - $first + 1;

	// Axis labels every decade, or every 50 years for long runs; just the ends for a
	// run within one decade
	$step = $span > 100 ? 50 : 10;

	echo '<h2>Items by year</h2>';
	echo '<div class="histogram" role="img" aria-label="Items per year, ' . $first . ' to ' . $last . '">';
	echo '<div class="histogram-bars">';
	for ($year = $first; $year <= $last; $year++)
	{
		$count = isset($counts[$year]) ? $counts[$year] : 0;
		$label = $year . ': ' . $count . ' item' . ($count == 1 ? '' : 's');
		echo '<div class="histogram-year" data-label="' . $label . '" title="' . $label . '">';
		if ($count > 0)
		{
			echo '<span class="histogram-bar" style="height:' . round(100 * $count / $most) . '%"></span>';
		}
		echo '</div>';
	}
	echo '</div>';

	echo '<div class="histogram-axis">';
	$labels = array();
	for ($year = $first; $year <= $last; $year++)
	{
		if ($year % $step == 0)
		{
			$labels[] = $year;
		}
	}
	if (count($labels) == 0)
	{
		$labels = array_unique(array($first, $last));
	}
	foreach ($labels as $year)
	{
		// centred under its bar
		$left = 100 * (($year - $first) + 0.5) / $span;
		echo '<span style="left:' . round($left, 2) . '%">' . $year . '</span>';
	}
	echo '</div>';
	echo '</div>';

	echo '<p class="hit-meta">Most in one year: ' . $most . '</p>';
}

//----------------------------------------------------------------------------------------
// A title (book or journal), like OpenAlex's page for a source: a summary, the
// libraries that contributed its items, and the items, as a list or a grid ($view).
// Rendered from get_title()'s JSON-LD.
function display_title($titleid, $view = 'grid')
{
	global $config;

	$title = get_title($titleid);

	if (!$title)
	{
		default_display('No title ' . htmlspecialchars($titleid) . ' in this index');
		return;
	}

	$name = isset($title->name) ? $title->name : $title->id;

	display_html_start($name . ' - ' . $config['site_name'], $title);
	display_navbar('');
	display_main_start();

	echo '<div class="results">';

	echo '<div class="title-header">';
	if (isset($title->thumbnailUrl))
	{
		echo '<img class="title-thumbnail" src="' . htmlspecialchars($title->thumbnailUrl) . '" alt="">';
	}
	echo '<div>';
	echo '<h1>' . htmlspecialchars($name) . '</h1>';
	if (isset($title->alternateName))
	{
		echo '<p class="hit-meta">' . htmlspecialchars($title->alternateName) . '</p>';
	}
	if (isset($title->author))
	{
		$names = array();
		foreach ($title->author as $author)
		{
			$names[] = $author->name;
		}
		echo '<p class="group-authors">' . htmlspecialchars(implode('; ', $names)) . '</p>';
	}
	echo '</div>';
	echo '</div>';

	// Years: a serial's own, or for a book the span of its items
	$years = array();
	if (isset($title->startDate))
	{
		$years = array($title->startDate, isset($title->endDate) ? $title->endDate : $title->startDate);
	}
	else
	{
		foreach ($title->hasPart as $item)
		{
			if (isset($item->datePublished))
			{
				$years[] = $item->datePublished;
			}
		}
		if (count($years) > 0)
		{
			$years = array(min($years), max($years));
		}
	}

	// Identifiers, with links where they resolve
	$identifiers = array();
	if (isset($title->sameAs))
	{
		foreach ($title->sameAs as $url)
		{
			$label = $url;
			if (preg_match('/doi.org\/(.*)$/', $url, $m))           { $label = 'DOI ' . $m[1]; }
			elseif (preg_match('/worldcat.org\/oclc\/(.*)$/', $url, $m)) { $label = 'OCLC ' . $m[1]; }
			elseif (preg_match('/wikidata.org\/entity\/(.*)$/', $url, $m)) { $label = 'Wikidata ' . $m[1]; }
			$identifiers[] = '<a href="' . htmlspecialchars($url) . '">' . htmlspecialchars($label) . '</a>';
		}
	}
	foreach (array('issn' => 'ISSN', 'isbn' => 'ISBN') as $property => $label)
	{
		if (isset($title->{$property}))
		{
			foreach ($title->{$property} as $value)
			{
				$identifiers[] = $label . ' ' . htmlspecialchars($value);
			}
		}
	}
	if (isset($title->identifier))
	{
		foreach ($title->identifier as $identifier)
		{
			$identifiers[] = htmlspecialchars(strtoupper($identifier->propertyID) . ' ' . $identifier->value);
		}
	}

	echo '<dl class="title-summary">';
	display_summary_row('Type', $title->type == 'Periodical' ? 'Journal or serial' : 'Book');
	display_summary_row('Years', count($years) > 0 ? htmlspecialchars($years[0] == $years[1] ? $years[0] : $years[0] . '–' . $years[1]) : '');
	display_summary_row('Language', isset($title->inLanguage) ? htmlspecialchars(language_name($title->inLanguage)) : '');
	display_summary_row('Subjects', isset($title->keywords) ? htmlspecialchars(implode('; ', $title->keywords)) : '');
	display_summary_row('Identifiers', implode('<br>', $identifiers));
	display_summary_row('BHL', '<a href="' . htmlspecialchars($title->id) . '">' . htmlspecialchars($title->id) . '</a>');
	echo '</dl>';

	// Counts over the items (all of them are listed)
	$libraries = array();
	$copyright = array();
	$licenses  = array();
	$holders   = array();
	foreach ($title->hasPart as $item)
	{
		if (isset($item->provider->name))   { $libraries[] = $item->provider->name; }
		if (isset($item->copyrightNotice))  { $copyright[] = $item->copyrightNotice; }
		$licenses[] = isset($item->license) ? license_label($item->license) : 'None';
		if (isset($item->copyrightHolder->name)) { $holders[] = $item->copyrightHolder->name; }
	}

	display_year_histogram($title->hasPart);
	display_counts('Contributing libraries', $libraries);
	display_counts('Copyright', $copyright);
	display_counts('Licence', $licenses);
	display_counts('Rights holder', $holders);

	$n = count($title->hasPart);
	echo '<div class="items-header">';
	echo '<h2>' . number_format($n) . ' item' . ($n == 1 ? '' : 's') . '</h2>';

	// List or grid of items; a link, so the view can be bookmarked
	echo '<ul class="view-toggle">';
	foreach (array('grid' => 'Grid', 'list' => 'List') as $key => $label)
	{
		$params = array('title' => (int)$titleid);
		if ($key != 'grid')
		{
			$params['view'] = $key;
		}
		echo '<li' . ($key == $view ? ' class="active"' : '') . '>';
		echo '<a href="?' . htmlspecialchars(http_build_query($params)) . '">' . $label . '</a>';
		echo '</li>';
	}
	echo '</ul>';
	echo '</div>';

	echo '<div class="items items-' . $view . '">';

	foreach ($title->hasPart as $item)
	{
		$label = isset($item->volumeNumber) ? format_volume($item->volumeNumber) : $item->id;

		$meta = array();
		if (isset($item->datePublished))  { $meta[] = $item->datePublished; }
		if (isset($item->provider->name)) { $meta[] = $item->provider->name; }
		if (isset($item->copyrightNotice)) { $meta[] = $item->copyrightNotice; }
		if (isset($item->license))         { $meta[] = license_label($item->license); }

		$href = local_page_url($item->id);

		echo '<div class="page-hit">';
		echo '<a class="page-thumbnail" href="' . htmlspecialchars($href) . '">';
		if (isset($item->thumbnailUrl))
		{
			echo '<img loading="lazy" src="' . htmlspecialchars($item->thumbnailUrl) . '" alt="">';
		}
		echo '</a>';
		echo '<div class="page-body">';
		echo '<a class="page-name" href="' . htmlspecialchars($href) . '">' . htmlspecialchars($label) . '</a>';
		echo '<p class="hit-meta">' . htmlspecialchars(implode(' · ', $meta)) . '</p>';
		echo '</div>';
		echo '</div>';
	}

	echo '</div>';

	echo '<p class="results-summary"><a href="api.php?title=' . (int)$titleid . '">JSON-LD</a></p>';

	echo '</div>';

	display_main_end();
	display_html_end();
}

//----------------------------------------------------------------------------------------
// An item (a scanned volume): a summary, then how its pages are divided into articles,
// as in bhl-article-coverage. Every page is shown in scan order, coloured by its article,
// so gaps between articles, and illustrations (plates) not in any article, stand out.
// A page in two articles (one ends and the next starts on it) shows both colours.
// Rendered from get_item()'s JSON-LD.
function display_item($itemid)
{
	global $config;

	$item = get_item($itemid);

	if (!$item)
	{
		default_display('No item ' . htmlspecialchars($itemid) . ' in this index');
		return;
	}

	$name  = isset($item->name) ? $item->name : $item->id;
	$label = isset($item->volumeNumber) ? format_volume($item->volumeNumber) : '';

	// The page viewer needs a manifest, which needs page sizes
	$readable = has_manifest($itemid);

	display_html_start(trim($name . ' ' . $label) . ' - ' . $config['site_name'], $item);
	display_navbar('');
	display_main_start();

	// Each article's colour (one of ten, in turn, so neighbours differ), and its pages
	$colour = array();
	$pages  = array();
	foreach ($item->hasPart as $i => $part)
	{
		$colour[$part->id] = $i % 10;
		$pages[$part->id]  = 0;
	}

	$in_articles = 0;
	$orphans     = 0;
	foreach ($item->itemListElement as $element)
	{
		$page = $element->item;
		if (isset($page->isPartOf))
		{
			$in_articles++;
			foreach ($page->isPartOf as $part)
			{
				if (isset($pages[$part->id]))
				{
					$pages[$part->id]++;
				}
			}
		}
		elseif (isset($page->genre) && in_array('Illustration', $page->genre))
		{
			$orphans++;
		}
	}

	$titles = is_array($item->isPartOf) ? $item->isPartOf : array();

	echo '<div class="results">';

	echo '<div class="title-header">';
	if (isset($item->thumbnailUrl))
	{
		$img = '<img class="title-thumbnail" src="' . htmlspecialchars($item->thumbnailUrl) . '" alt="">';
		echo $readable ? '<a href="' . htmlspecialchars(viewer_url(manifest_path($item->id))) . '">' . $img . '</a>' : $img;
	}
	echo '<div>';
	echo '<h1>' . htmlspecialchars($label != '' ? $label : $name) . '</h1>';
	if (count($titles) > 0)
	{
		$links = array();
		foreach ($titles as $title)
		{
			$links[] = array(isset($title->name) ? $title->name : $title->id, local_page_url($title->id));
		}
		echo '<p class="hit-meta">' . display_labels($links) . '</p>';
	}
	if ($readable)
	{
		echo '<p class="hit-meta"><a href="' . htmlspecialchars(viewer_url(manifest_path($item->id))) . '">Read this item</a></p>';
	}
	echo '</div>';
	echo '</div>';

	$n = $item->numberOfItems;

	echo '<dl class="title-summary">';
	display_summary_row('Year', isset($item->datePublished) ? htmlspecialchars($item->datePublished) : '');
	display_summary_row('Pages', number_format($n));
	display_summary_row('Articles', number_format(count($item->hasPart)));
	display_summary_row('In articles', $n > 0 ? number_format($in_articles) . ' of ' . number_format($n) . ' pages (' . round(100 * $in_articles / $n) . '%)' : '');
	display_summary_row('Unassigned plates', $orphans > 0 ? number_format($orphans) . ' illustration page' . ($orphans == 1 ? '' : 's') . ' not in any article' : '');
	display_summary_row('Library', isset($item->provider->name) ? htmlspecialchars($item->provider->name) : '');
	display_summary_row('Copyright', isset($item->copyrightNotice) ? htmlspecialchars($item->copyrightNotice) : '');
	display_summary_row('Licence', isset($item->license) ? '<a href="' . htmlspecialchars($item->license) . '">' . htmlspecialchars(license_label($item->license)) . '</a>' : '');
	display_summary_row('Rights holder', isset($item->copyrightHolder->name) ? htmlspecialchars($item->copyrightHolder->name) : '');
	display_summary_row('BHL', '<a href="' . htmlspecialchars($item->id) . '">' . htmlspecialchars($item->id) . '</a>');
	echo '</dl>';

	if ($n == 0)
	{
		echo '<p class="results-summary">No pages of this item are in the index.</p>';
	}
	else
	{
		// Article names, for tooltips
		$names = array();
		foreach ($item->hasPart as $part)
		{
			$names[$part->id] = isset($part->name) ? $part->name : $part->id;
		}

		// Background for a page: its article's colour, two colours split diagonally for a
		// page in two articles, or the hatching for a page in none
		$page_style = function ($page) use ($colour) {
			$parts = array();
			if (isset($page->isPartOf))
			{
				foreach ($page->isPartOf as $part)
				{
					if (isset($colour[$part->id]))
					{
						$parts[] = $part->id;
					}
				}
			}

			$classes = array();
			$style   = '';
			if (count($parts) == 0)
			{
				$classes[] = 'coverage-none';
			}
			elseif (count($parts) == 1)
			{
				$style = 'background:var(--part-' . $colour[$parts[0]] . ')';
			}
			else
			{
				$style = 'background:linear-gradient(135deg, var(--part-' . $colour[$parts[0]] . ') 50%, var(--part-' . $colour[$parts[1]] . ') 50%)';
			}

			if (isset($page->genre) && in_array('Illustration', $page->genre))
			{
				$classes[] = 'coverage-plate';
			}

			return array($classes, $style, $parts);
		};

		$tooltip = function ($page, $parts) use ($names) {
			$text = isset($page->name) ? $page->name : $page->id;
			if (isset($page->genre))
			{
				$text .= ' · ' . implode(', ', $page->genre);
			}
			if (count($parts) == 0)
			{
				$text .= ' · not in an article';
			}
			foreach ($parts as $id)
			{
				$text .= ' · ' . $names[$id];
			}
			return $text;
		};

		echo '<h2>Coverage</h2>';
		echo '<p class="hit-meta">Each page in scan order, coloured by the article it is in. '
			. '<span class="coverage-key coverage-none"></span> not in an article, '
			. '<span class="coverage-key coverage-plate-key"></span> illustration.</p>';

		// The whole item in one strip, then every page
		echo '<div class="coverage-strip" role="img" aria-label="' . number_format($in_articles) . ' of ' . number_format($n) . ' pages are in articles">';
		foreach ($item->itemListElement as $element)
		{
			list($classes, $style, $parts) = $page_style($element->item);
			$text = $tooltip($element->item, $parts);
			echo '<span class="' . implode(' ', $classes) . '" style="' . $style . '" data-parts="' . htmlspecialchars(implode(' ', $parts)) . '" title="' . htmlspecialchars($text) . '"></span>';
		}
		echo '</div>';

		echo '<div class="coverage-pages">';
		foreach ($item->itemListElement as $element)
		{
			$page = $element->item;
			list($classes, $style, $parts) = $page_style($page);
			$text = $tooltip($page, $parts);

			echo '<a class="coverage-page ' . implode(' ', $classes) . '" style="' . $style . '" data-parts="' . htmlspecialchars(implode(' ', $parts)) . '" href="' . htmlspecialchars($readable ? viewer_url(manifest_path($item->id), $page->id) : $page->id) . '" title="' . htmlspecialchars($text) . '">';
			echo '<span class="coverage-image">';
			if (isset($page->thumbnailUrl))
			{
				echo '<img loading="lazy" src="' . htmlspecialchars($page->thumbnailUrl) . '" alt="">';
			}
			echo '</span>';
			// A short label: "12" for "Page 12", "Pl. I" for "Vol. XV, Pl. I"; the tooltip has it all
			$short = isset($page->name) ? preg_replace(array('/^Page /', '/^.*, /'), '', $page->name) : $element->position;
			echo '<span class="coverage-label">' . htmlspecialchars($short) . '</span>';
			echo '</a>';
		}
		echo '</div>';
	}

	if (count($item->hasPart) > 0)
	{
		echo '<h2>' . number_format(count($item->hasPart)) . ' article' . (count($item->hasPart) == 1 ? '' : 's') . '</h2>';
		echo '<ol class="coverage-articles">';
		foreach ($item->hasPart as $part)
		{
			$meta = array();
			if (isset($part->pagination)) { $meta[] = 'pp. ' . $part->pagination; }
			$meta[] = number_format($pages[$part->id]) . ' page' . ($pages[$part->id] == 1 ? '' : 's') . ' in this item';

			echo '<li data-parts="' . htmlspecialchars($part->id) . '">';
			echo '<span class="coverage-key" style="background:var(--part-' . $colour[$part->id] . ')"></span>';
			echo '<div>';
			echo '<a href="' . htmlspecialchars(local_page_url($part->id)) . '">' . htmlspecialchars(isset($part->name) ? $part->name : $part->id) . '</a>';
			if (isset($part->author))
			{
				$authors = array();
				foreach ($part->author as $author)
				{
					$authors[] = $author->name;
				}
				echo '<p class="group-authors">' . htmlspecialchars(implode('; ', $authors)) . '</p>';
			}
			echo '<p class="hit-meta">' . htmlspecialchars(implode(' · ', $meta)) . '</p>';
			echo '</div>';
			echo '</li>';
		}
		echo '</ol>';
	}

	echo '<p class="results-summary">';
	if ($readable)
	{
		echo '<a href="iiif.php?item=' . (int)$itemid . '">IIIF manifest</a> · ';
	}
	echo '<a href="api.php?item=' . (int)$itemid . '">JSON-LD</a></p>';

	echo '</div>';

	display_main_end();

	// Hovering a page or an article highlights all the pages of its article(s)
	echo '<script>
	document.querySelectorAll("[data-parts]").forEach(function (el) {
		function mark(on) {
			el.dataset.parts.split(" ").filter(Boolean).forEach(function (id) {
				document.querySelectorAll("[data-parts~=\'" + id + "\']").forEach(function (other) {
					other.classList.toggle("coverage-active", on);
				});
			});
		}
		el.addEventListener("mouseenter", function () { mark(true); });
		el.addEventListener("mouseleave", function () { mark(false); });
	});
	</script>';

	display_html_end();
}

//----------------------------------------------------------------------------------------
// A part (an article, chapter...): its citation, where it was published and the item it
// was scanned in, then its pages, each opening the page viewer at that page. Rendered
// from get_part()'s JSON-LD.
function display_part($partid)
{
	global $config;

	$part = get_part($partid);

	if (!$part)
	{
		default_display('No article ' . htmlspecialchars($partid) . ' in this index');
		return;
	}

	$name = isset($part->name) ? $part->name : $part->id;

	// isPartOf is where it was published, then the scanned item that holds it
	$published = null;
	$item      = null;
	foreach (is_array($part->isPartOf) ? $part->isPartOf : array($part->isPartOf) as $container)
	{
		if (isset($container->id) && preg_match('/\/item\/\d+$/', $container->id))
		{
			$item = $container;
		}
		elseif (!$published)
		{
			$published = $container;
		}
	}

	$readable = works_with_manifests(array($part->id));
	$viewer   = isset($readable[$part->id]) ? viewer_url(manifest_path($part->id)) : '';

	display_html_start($name . ' - ' . $config['site_name'], $part);
	display_navbar('');
	display_main_start();

	echo '<div class="results">';

	echo '<div class="title-header">';
	if (isset($part->thumbnailUrl))
	{
		$img = '<img class="title-thumbnail" src="' . htmlspecialchars($part->thumbnailUrl) . '" alt="">';
		echo $viewer ? '<a href="' . htmlspecialchars($viewer) . '">' . $img . '</a>' : $img;
	}
	echo '<div>';
	echo '<h1>' . htmlspecialchars($name) . '</h1>';
	if (isset($part->author))
	{
		$names = array();
		foreach ($part->author as $author)
		{
			$names[] = $author->name;
		}
		echo '<p class="group-authors">' . htmlspecialchars(implode('; ', $names)) . '</p>';
	}
	if ($published)
	{
		$labels = container_labels((object)array('isPartOf' => $published));
		if (isset($part->datePublished)) { $labels[] = array($part->datePublished, null); }
		if (isset($part->pagination))    { $labels[] = array('pp. ' . $part->pagination, null); }
		echo '<p class="hit-meta">' . display_labels($labels) . '</p>';
	}
	if ($viewer)
	{
		echo '<p class="hit-meta"><a href="' . htmlspecialchars($viewer) . '">Read this article</a></p>';
	}
	echo '</div>';
	echo '</div>';

	$types = is_array($part->type) ? $part->type : array($part->type);
	$kind  = array('ScholarlyArticle' => 'Article', 'Chapter' => 'Chapter');

	$doi = '';
	if (isset($part->sameAs) && preg_match('/^https:\/\/doi.org\/(.*)$/', $part->sameAs, $m))
	{
		$doi = '<a href="' . htmlspecialchars($part->sameAs) . '">' . htmlspecialchars($m[1]) . '</a>';
	}

	$item_link = '';
	if ($item)
	{
		$label = trim((isset($item->name) ? $item->name : '') . ' ' . (isset($item->volumeNumber) ? format_volume($item->volumeNumber) : ''));
		$item_link = '<a href="' . htmlspecialchars(local_page_url($item->id)) . '">' . htmlspecialchars($label != '' ? $label : $item->id) . '</a>';
	}

	echo '<dl class="title-summary">';
	display_summary_row('Type', isset($kind[$types[0]]) ? $kind[$types[0]] : 'Other');
	display_summary_row('Year', isset($part->datePublished) ? htmlspecialchars($part->datePublished) : '');
	display_summary_row('Pages', isset($part->pagination) ? htmlspecialchars($part->pagination) : '');
	display_summary_row('DOI', $doi);
	display_summary_row('About', about_lineages_html($part));
	display_summary_row('Scanned in', $item_link);
	display_summary_row('Scans', number_format($part->numberOfItems) . ' page' . ($part->numberOfItems == 1 ? '' : 's'));
	display_summary_row('BHL', '<a href="' . htmlspecialchars($part->id) . '">' . htmlspecialchars($part->id) . '</a>');
	echo '</dl>';

	display_part_map($part, $viewer);

	display_part_names($part, $viewer);

	display_cite($partid);

	if ($part->numberOfItems > 0)
	{
		echo '<h2>Pages</h2>';
		echo '<div class="coverage-pages">';
		foreach ($part->itemListElement as $element)
		{
			$page = $element->item;
			$text = isset($page->name) ? $page->name : $page->id;
			if (isset($page->genre))
			{
				$text .= ' · ' . implode(', ', $page->genre);
			}
			$classes = isset($page->genre) && in_array('Illustration', $page->genre) ? ' coverage-plate' : '';

			echo '<a class="coverage-page' . $classes . '" href="' . htmlspecialchars($viewer ? viewer_url(manifest_path($part->id), $page->id) : $page->id) . '" title="' . htmlspecialchars($text) . '">';
			echo '<span class="coverage-image">';
			if (isset($page->thumbnailUrl))
			{
				echo '<img loading="lazy" src="' . htmlspecialchars($page->thumbnailUrl) . '" alt="">';
			}
			echo '</span>';
			$short = isset($page->name) ? preg_replace(array('/^Page /', '/^.*, /'), '', $page->name) : $element->position;
			echo '<span class="coverage-label">' . htmlspecialchars($short) . '</span>';
			echo '</a>';
		}
		echo '</div>';
	}

	echo '<p class="results-summary">';
	if ($viewer)
	{
		echo '<a href="iiif.php?part=' . (int)$partid . '">IIIF manifest</a> · ';
	}
	echo '<a href="api.php?part=' . (int)$partid . '">JSON-LD</a></p>';

	echo '</div>';

	display_main_end();
}

//----------------------------------------------------------------------------------------
// The map: every latitude and longitude pair found in page text (see geotag.php), as
// points from vector tiles (tile.php), drawn with MapLibre, beside the articles and
// volumes with points in view (display_map_results(), fetched as the map moves), or
// near a point that is clicked. $q limits both to pages with those words. Where the map is goes in the URL's
// hash, #zoom/lat/lon, so a view can be linked to.
function display_map($q)
{
	global $config;

	display_html_start(($q != '' ? $q . ' - ' : '') . 'Map - ' . $config['site_name']);
	display_navbar('');
	display_main_start();

	echo '<div class="map-layout">';
	echo '<div class="map-pane">';
	echo '<div id="site-map" role="region" aria-label="Map of points in the text"></div>';
	echo '<div class="map-legend" aria-hidden="true">Pages'
		. '<span><i style="background:#059669"></i>1</span>'
		. '<span><i style="background:#047857"></i>2–4</span>'
		. '<span><i style="background:#065f46"></i>5–19</span>'
		. '<span><i style="background:#064e3b"></i>20+</span></div>';
	echo '</div>';
	echo '<aside class="map-side">';
	echo '<form class="map-filter" method="get" action="index.php">';
	echo '<input type="hidden" name="map" value="1">';
	echo '<input type="search" name="q" value="' . htmlspecialchars($q) . '" placeholder="Only pages with these words, e.g. Gulella" aria-label="Only pages with these words">';
	echo '<button type="submit">Filter</button>';
	echo '</form>';
	echo '<p class="hit-meta">Every latitude and longitude pair found in the text of ' . htmlspecialchars($config['site_name']) . '. Click a point to list its pages.</p>';
	echo '<div class="map-results" aria-live="polite"><p class="results-summary">Loading…</p></div>';
	echo '<noscript><p>The map needs JavaScript.</p></noscript>';
	echo '</aside>';
	echo '</div>';

	echo '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/5.24.0/maplibre-gl.css">';
	echo '<script src="https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/5.24.0/maplibre-gl.js"></script>';
	echo '<script>var map_query = ' . json_encode($q, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) . ';</script>';

	echo <<<'JS'
<script>
(function () {
	var results = document.querySelector(".map-results");

	// Points come as vector tiles (tile.php, from Elasticsearch), one point per small
	// fixed cell with _count pages, so every point shows and none move as the map moves
	var tiles = new URL("tile.php", document.baseURI).href + "?z={z}&x={x}&y={y}"
		+ (map_query ? "&q=" + encodeURIComponent(map_query) : "");

	// Where to start: the hash (#zoom/lat/lon), or the world
	var center = [20, 15];
	var zoom = 1.5;
	var m = location.hash.match(/^#([\d.]+)\/(-?[\d.]+)\/(-?[\d.]+)$/);
	if (m) {
		zoom = parseFloat(m[1]);
		center = [parseFloat(m[3]), parseFloat(m[2])];
	}

	// Darker for more pages (one hue, so it reads as "more", not as a category)
	var count = ["get", "_count"];
	var map = new maplibregl.Map({
		container: "site-map",
		center: center,
		zoom: zoom,
		maxZoom: 18,
		style: {
			version: 8,
			sources: {
				osm: {
					type: "raster",
					tiles: ["https://tile.openstreetmap.org/{z}/{x}/{y}.png"],
					tileSize: 256,
					maxzoom: 19,
					attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
				},
				points: { type: "vector", tiles: [tiles], maxzoom: 14 }
			},
			layers: [
				{ id: "osm", type: "raster", source: "osm" },
				{
					id: "points",
					type: "circle",
					source: "points",
					"source-layer": "aggs",
					paint: {
						"circle-color": ["step", count, "#059669", 2, "#047857", 5, "#065f46", 20, "#064e3b"],
						"circle-radius": ["interpolate", ["linear"], ["zoom"],
							0, ["step", count, 2.5, 5, 3, 20, 3.5],
							4, ["step", count, 3.5, 5, 4, 20, 5],
							8, ["step", count, 5, 5, 6, 20, 7],
							12, ["step", count, 6, 5, 7, 20, 8]],
						"circle-stroke-color": "#ffffff",
						"circle-stroke-width": ["interpolate", ["linear"], ["zoom"], 0, 0.5, 4, 1, 8, 1.5]
					}
				}
			]
		}
	});
	map.addControl(new maplibregl.NavigationControl({ showCompass: false }), "top-left");

	function format(lat, lon) {
		return Math.abs(lat).toFixed(3) + "° " + (lat < 0 ? "S" : "N") + ", "
			+ Math.abs(lon).toFixed(3) + "° " + (lon < 0 ? "W" : "E");
	}

	// The list beside the map: what has points in an area (west, south, east, north)
	var list_bbox = null;
	var list_near = null;
	var run = 0;

	function list(bbox, from, near) {
		var mine = ++run;
		list_bbox = bbox;
		list_near = near || null;
		var p = new URLSearchParams({ map: 1, fragment: 1, bbox: bbox.map(function (v) { return v.toFixed(5); }).join(","), q: map_query, from: from || 0 });
		if (near) {
			p.set("near", 1);
		}
		fetch("index.php?" + p.toString())
			.then(function (r) { return r.text(); })
			.then(function (html) {
				if (mine !== run) {
					return;
				}
				var head = near
					? '<p class="map-near">Near ' + format(near.lat, near.lng)
						+ ' <button type="button" data-reset>Everything in view</button></p>'
					: "";
				results.innerHTML = head + html;
				results.scrollTop = 0;
			});
	}

	function view_bbox() {
		var b = map.getBounds();
		return [b.getWest(), b.getSouth(), b.getEast(), b.getNorth()];
	}

	var timer = null;
	map.on("moveend", function () {
		var c = map.getCenter();
		history.replaceState(null, "", "#" + map.getZoom().toFixed(2) + "/" + c.lat.toFixed(4) + "/" + c.lng.toFixed(4));
		clearTimeout(timer);
		timer = setTimeout(function () { list(view_bbox(), 0); }, 250);
	});

	// A point: how many pages on hover; click to list them (and any just beside it)
	var tip = new maplibregl.Popup({ closeButton: false, closeOnClick: false, offset: 8 });
	map.on("mousemove", "points", function (e) {
		map.getCanvas().style.cursor = "pointer";
		var f = e.features[0];
		var n = f.properties._count;
		tip.setLngLat(f.geometry.coordinates).setText(n.toLocaleString() + " page" + (n === 1 ? "" : "s")).addTo(map);
	});
	map.on("mouseleave", "points", function () {
		map.getCanvas().style.cursor = "";
		tip.remove();
	});
	map.on("click", "points", function (e) {
		var r = 6;
		var sw = map.unproject([e.point.x - r, e.point.y + r]);
		var ne = map.unproject([e.point.x + r, e.point.y - r]);
		list([sw.lng, sw.lat, ne.lng, ne.lat], 0, e.lngLat);
	});

	results.addEventListener("click", function (event) {
		if (event.target.closest("button[data-reset]")) {
			list(view_bbox(), 0);
			return;
		}
		var button = event.target.closest("button[data-from]");
		if (button) {
			list(list_bbox, parseInt(button.dataset.from, 10), list_near);
		}
	});

	// The list for where the map starts (not waiting for "load", which waits for every
	// base map tile)
	list(view_bbox(), 0);
})();
</script>
JS;

	display_main_end();
	display_html_end();
}

//----------------------------------------------------------------------------------------
// The articles and volumes with points in an area, for the side of the map, as an HTML
// fragment (from search_text()'s JSON-LD, as api.php?bbox= gives), with buttons for more.
// $near: the area is round a point that was clicked, not the map's view.
function display_map_results($q, $bbox, $from, $near = false)
{
	$size = 20;

	if (!$bbox)
	{
		echo '<p class="results-summary">No area given.</p>';
		return;
	}

	try
	{
		$list = json_decode(json_encode(search_text($q, $from, $size, 3, $bbox)));
	}
	catch (Exception $e)
	{
		echo '<div class="error">' . htmlspecialchars($e->getMessage()) . '</div>';
		return;
	}

	$count = count($list->itemListElement);
	$n     = $list->numberOfItems;

	echo '<p class="results-summary">' . number_format($n) . ' article' . ($n == 1 ? '' : 's') . ' or volume' . ($n == 1 ? '' : 's') . ' with points ' . ($near ? 'here' : 'in view');
	if ($count > 0)
	{
		echo ', showing ' . number_format($from + 1) . '–' . number_format($from + $count);
	}
	$api = array('bbox' => implode(',', $bbox));
	if ($q != '')
	{
		$api['q'] = $q;
	}
	echo ' · <a href="api.php?' . htmlspecialchars(http_build_query($api)) . '">JSON-LD</a></p>';

	$ids = array();
	foreach ($list->itemListElement as $element)
	{
		$ids[] = $element->item->id;
	}
	$readable = works_with_manifests($ids);

	foreach ($list->itemListElement as $element)
	{
		display_result($element->item, $readable, $q);
	}

	if ($from > 0 || $from + $size < $n)
	{
		echo '<div class="pager">';
		echo $from > 0 ? '<button type="button" data-from="' . max(0, $from - $size) . '">← Previous</button>' : '<span></span>';
		echo $from + $size < $n ? '<button type="button" data-from="' . ($from + $size) . '">Next →</button>' : '<span></span>';
		echo '</div>';
	}
}

//----------------------------------------------------------------------------------------
// A link to a place in the taxon browser
function taxa_url($path, $q = '', $from = 0, $mentions = false)
{
	$params = array('taxon' => (string)$path);
	if ($q != '')
	{
		$params['q'] = $q;
	}
	if ($mentions)
	{
		$params['mentions'] = 1;
	}
	if ($from > 0)
	{
		$params['from'] = $from;
	}

	return 'index.php?' . http_build_query($params);
}

//----------------------------------------------------------------------------------------
// A taxon's name, in italics for genera and below as names are printed, with its rank
function display_taxon_name($taxon, $with_rank = true)
{
	$rank = isset($taxon->taxonRank) ? $taxon->taxonRank : '';
	$italic = in_array($rank, array('genus', 'subgenus', 'section', 'species', 'subspecies', 'variety', 'form', 'infraspecific name'));

	$html = htmlspecialchars($taxon->name);
	if ($italic)
	{
		$html = '<i>' . $html . '</i>';
	}
	if ($with_rank && $rank != '')
	{
		$html .= ' <span class="taxon-rank">' . htmlspecialchars($rank) . '</span>';
	}

	return $html;
}

//----------------------------------------------------------------------------------------
// Browse pages by what they are about (see bhlcol/classify.php): on the left the taxon
// at $path, its lineage and its children with counts, which are links further down; on
// the right the articles and volumes with pages about it, as in text search (from
// search_taxon()'s JSON-LD, as api.php?taxon= gives). $q narrows both to pages with those
// words. $name goes to the taxon a name places in CoL (or, for a homonym, offers each);
// if the name is a synonym, the page says so ($as, the name the reader asked for).
// With $mentions, the results are the pages naming the taxon by any of its names,
// instead of those about it.
function display_taxa($path, $q, $from, $name = '', $as = '', $mentions = false)
{
	global $config;

	$size = 20;

	// Going to a taxon by name
	$choices = array();
	if ($name != '')
	{
		$choices = taxon_paths_for_name($name);
		if (count($choices) == 1)
		{
			$taxon = reset($choices);
			$url = taxa_url(key($choices), $q);
			if (isset($taxon->alternateName))
			{
				$url .= '&as=' . rawurlencode($name);
			}
			header('Location: ' . $url, true, 302);
			return;
		}
	}

	$error = '';
	$list  = null;

	try
	{
		$list = json_decode(json_encode(search_taxon($path, $q, $from, $size, 3, $mentions)));
	}
	catch (Exception $e)
	{
		$error = $e->getMessage();
	}

	$node = $list ? $list->about : null;

	display_html_start(($node && $path ? $node->name . ' - ' : '') . 'Taxa - ' . $config['site_name'], $list);
	display_navbar('');
	display_main_start();

	echo '<div class="browser">';
	echo '<div class="browser-columns">';

	// The tree
	echo '<aside class="facets taxon-tree">';

	echo '<form method="get" action="index.php">';
	echo '<input type="hidden" name="taxon" value="">';
	if ($q != '')
	{
		echo '<input type="hidden" name="q" value="' . htmlspecialchars($q) . '">';
	}
	echo '<input class="facet-filter" type="search" name="name" value="' . htmlspecialchars($name) . '" placeholder="Go to a taxon, e.g. Gulella" aria-label="Go to a taxon by name">';
	echo '</form>';

	if ($name != '')
	{
		if (count($choices) == 0)
		{
			echo '<p class="hit-meta">No taxon called ' . htmlspecialchars($name) . ': it is not a name the Catalogue of Life has among those found in the text.</p>';
		}
		else
		{
			echo '<h3>Which ' . htmlspecialchars($name) . '?</h3>';
			echo '<ul class="facet">';
			foreach ($choices as $choice_path => $taxon)
			{
				// Where it is: the second and third levels of its lineage (kingdom and
				// phylum, under a domain)
				$lineage = array();
				for ($t = $taxon; isset($t->parentTaxon); $t = $t->parentTaxon)
				{
					array_unshift($lineage, $t->parentTaxon->name);
				}
				$context = array_slice($lineage, 1, 2);
				$href = taxa_url($choice_path, $q) . (isset($taxon->alternateName) ? '&as=' . rawurlencode($name) : '');
				echo '<li><a href="' . htmlspecialchars($href) . '"' . (isset($taxon->description) ? ' title="' . htmlspecialchars($taxon->description) . '"' : '') . '>'
					. '<span class="facet-name">' . display_taxon_name($taxon)
					. ' <span class="taxon-rank">' . htmlspecialchars(implode(', ', $context)) . (isset($taxon->alternateName) ? ' (as ' . htmlspecialchars($taxon->alternateName) . ')' : '') . '</span></span></a></li>';
			}
			echo '</ul>';
		}
	}

	if ($node)
	{
		// Lineage, from the top
		$lineage = array();
		$t = $node;
		while (isset($t->parentTaxon))
		{
			$t = $t->parentTaxon;
			array_unshift($lineage, $t);
		}

		echo '<ul class="taxon-lineage">';
		echo '<li><a href="' . htmlspecialchars(taxa_url('', $q)) . '">All taxa</a></li>';
		foreach ($lineage as $ancestor)
		{
			echo '<li><a href="' . htmlspecialchars(taxa_url($ancestor->identifier, $q)) . '">' . display_taxon_name($ancestor) . '</a></li>';
		}
		echo '</ul>';

		echo '<h3 class="taxon-current">' . ($path ? display_taxon_name($node) : 'All taxa') . '</h3>';

		// Arrived here by a name that is not this taxon's accepted name
		if ($path && $as != '' && strcasecmp($as, $node->name) != 0)
		{
			$status = 'another name for';
			foreach (taxon_paths_for_name($as) as $p => $t)
			{
				if ($p == $path && isset($t->description))
				{
					$status = preg_replace('/^.* is (an? .*) of .*$/', '$1 of', $t->description);
				}
			}
			echo '<p class="hit-meta"><i>' . htmlspecialchars($as) . '</i> is ' . htmlspecialchars($status) . ' ' . display_taxon_name($node, false) . ' in the Catalogue of Life.</p>';
		}
		echo '<p class="hit-meta">' . number_format($node->numberOfItems) . ' page' . ($node->numberOfItems == 1 ? '' : 's') . ' about ' . ($path ? 'it' : 'a taxon');
		if ($path)
		{
			echo ' · <a href="' . htmlspecialchars($node->id) . '">CoL</a>';
		}
		echo '</p>';

		if (count($node->childTaxon) > 0)
		{
			echo '<ul class="facet">';
			foreach ($node->childTaxon as $child)
			{
				echo '<li><a href="' . htmlspecialchars(taxa_url($child->identifier, $q)) . '" title="' . htmlspecialchars($child->name) . '">';
				echo '<span class="facet-name">' . display_taxon_name($child) . '</span>';
				echo '<span class="facet-count">' . number_format($child->numberOfItems) . '</span>';
				echo '</a></li>';
			}
			echo '</ul>';
		}
	}

	echo '<form class="taxon-words" method="get" action="index.php">';
	echo '<input type="hidden" name="taxon" value="' . htmlspecialchars((string)$path) . '">';
	echo '<input class="facet-filter" type="search" name="q" value="' . htmlspecialchars($q) . '" placeholder="Only pages with these words" aria-label="Only pages with these words">';
	echo '</form>';

	echo '<p class="hit-meta">What pages are about: the clades holding most of the scientific names in their text, by the Catalogue of Life.</p>';

	echo '</aside>';

	// The results
	echo '<div class="results">';

	if ($error != '')
	{
		echo '<div class="error">' . htmlspecialchars($error) . '</div>';
	}
	elseif (!$path)
	{
		echo '<p class="results-summary">Choose a taxon to see the articles and volumes about it.</p>';
	}
	else
	{
		$count = count($list->itemListElement);
		$n     = $list->numberOfItems;

		// About it (what its pages are mostly about) or naming it (by any name)
		echo '<p class="taxon-views">';
		echo $mentions ? '<a href="' . htmlspecialchars(taxa_url($path, $q)) . '">About it</a>' : '<b>About it</b>';
		echo ' · ';
		echo $mentions ? '<b>Naming it</b>' : '<a href="' . htmlspecialchars(taxa_url($path, $q, 0, true)) . '">Naming it</a>';
		echo ' <span class="taxon-rank">(by its accepted name or a synonym)</span></p>';

		echo '<p class="results-summary">' . number_format($n) . ' article' . ($n == 1 ? '' : 's') . ' or volume' . ($n == 1 ? '' : 's') . ' with pages ' . ($mentions ? 'naming ' : 'about ') . display_taxon_name($node, false);
		if ($count > 0)
		{
			echo ', showing ' . number_format($from + 1) . '–' . number_format($from + $count);
		}
		$api = array('taxon' => $path);
		if ($q != '')
		{
			$api['q'] = $q;
		}
		if ($mentions)
		{
			$api['mentions'] = 1;
		}
		echo ' · <a href="api.php?' . htmlspecialchars(http_build_query($api)) . '">JSON-LD</a></p>';

		$ids = array();
		foreach ($list->itemListElement as $element)
		{
			$ids[] = $element->item->id;
		}
		$readable = works_with_manifests($ids);

		foreach ($list->itemListElement as $element)
		{
			display_result($element->item, $readable, $q);
		}

		echo '<div class="pager">';
		echo '<span>' . ($from > 0 ? '<a href="' . htmlspecialchars(taxa_url($path, $q, max(0, $from - $size), $mentions)) . '">← Previous</a>' : '') . '</span>';
		echo '<span>' . ($from + $size < $n ? '<a href="' . htmlspecialchars(taxa_url($path, $q, $from + $size, $mentions)) . '">Next →</a>' : '') . '</span>';
		echo '</div>';
	}

	echo '</div>';

	echo '</div>';
	echo '</div>';

	display_main_end();
	display_html_end();
}

//----------------------------------------------------------------------------------------
// The scientific names in an article's text (its about and mentions, see
// add_taxa_jsonld() in records.php): those it publishes as new, each with the pages it
// is new on, then, folded away, every name it mentions. Each name searches for itself.
function display_part_names($part, $viewer)
{
	if (!isset($part->mentions))
	{
		return;
	}

	$search = function ($name) {
		return '<a href="?q=' . htmlspecialchars(rawurlencode($name)) . '">' . htmlspecialchars($name) . '</a>';
	};

	echo '<h2>Names</h2>';

	// The names published as new: about also holds the article's lineages (see
	// about_taxa_jsonld() in search.php), which have a path as identifier
	$new = array_values(array_filter(isset($part->about) ? $part->about : array(), function ($taxon) {
		return !isset($taxon->identifier);
	}));

	if (count($new) > 0)
	{
		// The pages each new name is new on
		$pages = array();
		foreach ($part->itemListElement as $element)
		{
			$page = $element->item;
			foreach (isset($page->about) ? $page->about : array() as $taxon)
			{
				$href  = $viewer ? viewer_url(manifest_path($part->id), $page->id) : $page->id;
				$label = isset($page->name) ? preg_replace('/^Page /', 'p. ', $page->name) : '[' . $element->position . ']';
				$pages[$taxon->name][] = '<a href="' . htmlspecialchars($href) . '">' . htmlspecialchars($label) . '</a>';
			}
		}

		echo '<p class="hit-meta">' . number_format(count($new)) . ' name' . (count($new) == 1 ? '' : 's')
			. ' marked as new in the text (sp. nov., gen. nov., comb. nov., nom. nov. and so on). Found by machine, so check them against the page.</p>';
		echo '<ul class="name-list name-list-new">';
		foreach ($new as $taxon)
		{
			echo '<li>' . $search($taxon->name);
			if (isset($pages[$taxon->name]))
			{
				echo ' <span class="name-pages">' . implode(', ', array_unique($pages[$taxon->name])) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	$names = array();
	foreach ($part->mentions as $taxon)
	{
		$names[] = $taxon->name;
	}
	sort($names);

	echo '<details class="name-details"' . (count($new) > 0 ? '' : ' open') . '>';
	echo '<summary>' . number_format(count($names)) . ' name' . (count($names) == 1 ? '' : 's') . ' mentioned</summary>';
	echo '<ul class="name-list">';
	foreach ($names as $name)
	{
		echo '<li>' . $search($name) . '</li>';
	}
	echo '</ul>';
	echo '</details>';
}

//----------------------------------------------------------------------------------------
// A map of the points (latitude and longitude pairs) in a part's text, from its pages'
// spatialCoverage; each point lists the pages it is on, opening the page viewer at that
// page ($viewer is the viewer's URL, or '' to link to BHL). Nothing if it has none.
function display_part_map($part, $viewer)
{
	$points = array();
	foreach ($part->itemListElement as $element)
	{
		$page = $element->item;
		if (!isset($page->spatialCoverage))
		{
			continue;
		}
		$href = $viewer ? viewer_url(manifest_path($part->id), $page->id) : $page->id;
		foreach ($page->spatialCoverage as $place)
		{
			$key = $place->geo->latitude . ',' . $place->geo->longitude;
			if (!isset($points[$key]))
			{
				$points[$key] = array('lat' => $place->geo->latitude, 'lon' => $place->geo->longitude, 'pages' => array());
			}
			$points[$key]['pages'][$page->id] = array(isset($page->name) ? $page->name : $page->id, $href);
		}
	}

	if (count($points) == 0)
	{
		return;
	}

	$data = array();
	foreach ($points as $point)
	{
		$point['pages'] = array_values($point['pages']);
		$data[] = $point;
	}

	echo '<h2>Map</h2>';
	echo '<p class="hit-meta">' . number_format(count($data)) . ' point' . (count($data) == 1 ? '' : 's') . ' (latitude and longitude) found in the text.</p>';
	echo '<div class="part-map" role="region" aria-label="Map of points in the text"></div>';
	echo '<script type="application/json" id="part-map-data">' . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . '</script>';
	echo '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">';
	echo '<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>';

	echo <<<'JS'
<script>
(function () {
	var el = document.querySelector(".part-map");
	if (!window.L || !el) {
		return;
	}
	var points = JSON.parse(document.getElementById("part-map-data").textContent);

	var map = L.map(el, { scrollWheelZoom: false });
	L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
		maxZoom: 18,
		attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
	}).addTo(map);

	function format(lat, lon) {
		return Math.abs(lat).toFixed(4) + "° " + (lat < 0 ? "S" : "N") + ", "
			+ Math.abs(lon).toFixed(4) + "° " + (lon < 0 ? "W" : "E");
	}

	function escape(s) {
		var div = document.createElement("div");
		div.textContent = s;
		return div.innerHTML;
	}

	var bounds = [];
	points.forEach(function (p) {
		var links = p.pages.map(function (page) {
			return '<a href="' + escape(page[1]) + '">' + escape(page[0]) + "</a>";
		});
		L.circleMarker([p.lat, p.lon], {
			radius: 6, weight: 2, color: "#ffffff", fillColor: "#059669", fillOpacity: 0.9
		}).bindPopup(format(p.lat, p.lon) + "<br>" + links.join(", ")).addTo(map);
		bounds.push([p.lat, p.lon]);
	});

	map.fitBounds(bounds, { padding: [24, 24], maxZoom: 9 });
})();
</script>
JS;
}

//----------------------------------------------------------------------------------------
// Citing a part: the reference in a choice of styles, to copy, and BibTeX, RIS and
// CSL-JSON to download. The CSL-JSON comes from api.php?part=N&format=csl, and
// citation.js (large, so loaded only when this section comes into view) formats it.
function display_cite($partid)
{
	$csl_url = 'api.php?part=' . (int)$partid . '&format=csl';

	echo '<section class="cite" data-csl="' . htmlspecialchars($csl_url) . '">';
	echo '<h2>Cite</h2>';
	echo '<div class="cite-bar">';
	echo '<div class="cite-styles" role="group" aria-label="Citation style">';
	foreach (array('apa' => 'APA', 'harvard1' => 'Harvard', 'vancouver' => 'Vancouver') as $template => $label)
	{
		echo '<button type="button" data-template="' . $template . '"' . ($template == 'apa' ? ' aria-pressed="true"' : ' aria-pressed="false"') . '>' . $label . '</button>';
	}
	echo '</div>';
	echo '<button type="button" class="cite-copy" disabled>Copy</button>';
	echo '</div>';
	echo '<div class="cite-output" aria-live="polite">Formatting the reference…</div>';
	// BibTeX and RIS appear once citation.js has made them
	echo '<p class="hit-meta cite-downloads">Download '
		. '<span hidden><a class="cite-download" data-format="bibtex" data-ext="bib" data-type="application/x-bibtex">BibTeX</a> · </span>'
		. '<span hidden><a class="cite-download" data-format="ris" data-ext="ris" data-type="application/x-research-info-systems">RIS</a> · </span>'
		. '<a href="' . htmlspecialchars($csl_url) . '">CSL-JSON</a></p>';
	echo '</section>';

	echo <<<'JS'
<script>
(function () {
	var section = document.querySelector(".cite");
	var output  = section.querySelector(".cite-output");
	var copy    = section.querySelector(".cite-copy");
	var buttons = section.querySelectorAll(".cite-styles button");
	var cite    = null;

	var template = "apa";
	try { template = localStorage.getItem("cite-template") || template; } catch (e) {}
	if (!section.querySelector('[data-template="' + template + '"]')) { template = "apa"; }

	function show() {
		buttons.forEach(function (b) { b.setAttribute("aria-pressed", b.dataset.template == template ? "true" : "false"); });
		if (!cite) { return; }
		output.innerHTML = cite.format("bibliography", { format: "html", template: template, lang: "en-US" });
		// A single reference needs no "1."
		output.querySelectorAll(".csl-left-margin").forEach(function (el) { el.remove(); });
	}

	buttons.forEach(function (b) {
		b.addEventListener("click", function () {
			template = b.dataset.template;
			try { localStorage.setItem("cite-template", template); } catch (e) {}
			show();
		});
	});

	// Copy as rich text (italics survive pasting into a word processor) and plain text
	copy.addEventListener("click", function () {
		var entry = output.querySelector(".csl-entry") || output;
		var html  = entry.innerHTML.trim();
		var text  = entry.textContent.replace(/\s+/g, " ").trim();
		var done  = function () { copy.textContent = "Copied"; setTimeout(function () { copy.textContent = "Copy"; }, 1500); };
		if (window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
			navigator.clipboard.write([new ClipboardItem({
				"text/html":  new Blob([html], { type: "text/html" }),
				"text/plain": new Blob([text], { type: "text/plain" })
			})]).then(done, function () { navigator.clipboard.writeText(text).then(done); });
		} else if (navigator.clipboard) {
			navigator.clipboard.writeText(text).then(done);
		}
	});

	function start() {
		var script = document.createElement("script");
		script.src = "https://cdn.jsdelivr.net/npm/citation-js@0.9.0/build/citation.min.js";
		script.onload = function () {
			fetch(section.dataset.csl)
				.then(function (r) { return r.json(); })
				.then(function (csl) {
					var Cite = require("citation-js");
					cite = new Cite(csl);
					show();
					copy.disabled = false;
					section.querySelectorAll(".cite-download").forEach(function (a) {
						var blob = new Blob([cite.format(a.dataset.format)], { type: a.dataset.type });
						a.href = URL.createObjectURL(blob);
						a.download = csl[0].id + "." + a.dataset.ext;
						a.parentNode.hidden = false;
					});
				})
				.catch(function () { output.textContent = "Could not format the reference."; });
		};
		script.onerror = function () { output.textContent = "Could not load the citation formatter."; };
		document.head.appendChild(script);
	}

	if ("IntersectionObserver" in window) {
		var observer = new IntersectionObserver(function (entries) {
			if (entries.some(function (e) { return e.isIntersecting; })) {
				observer.disconnect();
				start();
			}
		}, { rootMargin: "300px" });
		observer.observe(section);
	} else {
		start();
	}
})();
</script>
JS;
}

//----------------------------------------------------------------------------------------
// ?page=PageID, the stable link to a BHL page (page_link()). It redirects to the page in
// its item's viewer if we have the item's page images, otherwise to the item's page here,
// otherwise says we don't have it. A redirect, not a page of its own, so the link stays
// the same when where we show the page changes (e.g. when an item gets its OCR).
function resolve_page($pageid)
{
	global $config;

	$itemid = 0;

	// Pages we have images and OCR for (one item per page)
	try
	{
		$stmt = words_pdo()->prepare('SELECT ItemID FROM page WHERE PageID = ?');
		$stmt->execute(array($pageid));
		$itemid = (int)$stmt->fetchColumn();
	}
	catch (Exception $e)
	{
		// No page sizes, so no viewer
	}

	if ($itemid && has_manifest($itemid))
	{
		header('Location: ' . viewer_url('iiif.php?item=' . $itemid . '&text=word',
			'https://www.biodiversitylibrary.org/page/' . $pageid), true, 302);
		return;
	}

	// Otherwise the item's page here, if we have the item
	if (!$itemid && $config['bhlpdo'])
	{
		$stmt = $config['bhlpdo']->prepare('SELECT ItemID FROM page WHERE PageID = ? LIMIT 1');
		$stmt->execute(array($pageid));
		$itemid = (int)$stmt->fetchColumn();
	}

	if ($itemid && get_item($itemid))
	{
		header('Location: ?item=' . $itemid, true, 302);
		return;
	}

	http_response_code(404);
	default_display('No page ' . $pageid . ' in this index (try <a href="https://www.biodiversitylibrary.org/page/'
		. $pageid . '">BHL</a>)');
}

//----------------------------------------------------------------------------------------
function main()
{
	$query = '';
		
	// If no query parameters 
	if (count($_GET) == 0)
	{
		default_display();
		exit(0);
	}
		
	// Error message
	if (isset($_GET['error']))
	{	
		$error_msg = $_GET['error'];		
		default_display($error_msg);
		exit(0);			
	}
	
	// Show a title
	if (isset($_GET['title']))
	{
		$view = isset($_GET['view']) && $_GET['view'] == 'list' ? 'list' : 'grid';
		display_title((int)$_GET['title'], $view);
		exit(0);
	}

	// Show an item
	if (isset($_GET['item']))
	{
		display_item((int)$_GET['item']);
		exit(0);
	}

	// The map of points in the text, or (fragment) the list beside it for an area
	if (isset($_GET['map']))
	{
		$query = isset($_GET['q']) ? trim($_GET['q']) : '';
		if (isset($_GET['fragment']))
		{
			$from = isset($_GET['from']) ? max(0, (int)$_GET['from']) : 0;
			display_map_results($query, isset($_GET['bbox']) ? parse_bbox($_GET['bbox']) : null, $from, isset($_GET['near']));
		}
		else
		{
			display_map($query);
		}
		exit(0);
	}

	// Browse what pages are about by the Catalogue of Life classification
	if (isset($_GET['taxon']))
	{
		$query = isset($_GET['q']) ? trim($_GET['q']) : '';
		$from  = isset($_GET['from']) ? max(0, (int)$_GET['from']) : 0;
		$name  = isset($_GET['name']) ? trim($_GET['name']) : '';
		$as    = isset($_GET['as']) ? trim($_GET['as']) : '';

		display_taxa(parse_taxon_path($_GET['taxon']), $query, $from, $name, $as, !empty($_GET['mentions']));
		exit(0);
	}

	// A BHL page, by its PageID: the stable link to a page, which goes to wherever we
	// show it
	if (isset($_GET['page']))
	{
		resolve_page((int)$_GET['page']);
		exit(0);
	}

	// Show an article
	if (isset($_GET['part']))
	{
		display_part((int)$_GET['part']);
		exit(0);
	}

	// Browse titles, with or without a text filter
	if (isset($_GET['type']) && $_GET['type'] == 'titles')
	{
		$query = isset($_GET['q']) ? trim($_GET['q']) : '';
		$from  = isset($_GET['from']) ? max(0, (int)$_GET['from']) : 0;

		display_titles($query, title_filters($_GET), $from);
		exit(0);
	}

	// Show search
	if (isset($_GET['q']))
	{	
		$query = $_GET['q'];
		$from  = isset($_GET['from']) ? max(0, (int)$_GET['from']) : 0;
		$type  = isset($_GET['type']) && isset(search_types()[$_GET['type']]) ? $_GET['type'] : 'all';

		display_search($query, $type, $from);
		
		exit(0);
	}

}

main();