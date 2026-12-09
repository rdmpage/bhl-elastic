<?php

// Search, returning results as JSON-LD (a schema.org ItemList). The API returns this
// as is and the web page renders it, so both always show the same thing.

require_once (dirname(__FILE__) . '/config.inc.php');
require_once (dirname(__FILE__) . '/elastic.php');
require_once (dirname(__FILE__) . '/bhl.php');

//----------------------------------------------------------------------------------------
function create_context()
{
	$context = new stdclass;
	$context->{'@vocab'} = 'http://schema.org/';

	// flatten id and type using aliases
	$context->id = '@id';
	$context->type = '@type';

	// Google's term for the relevance score of a search hit
	$context->resultScore = 'http://schema.googleapis.com/resultScore';

	return $context;
}

//----------------------------------------------------------------------------------------
// Documents by id, as array(id => _source), in one _mget. Ids not in the index are
// left out.
function fetch_docs($elastic, $ids, $fields)
{
	$docs = array();

	if (count($ids) == 0)
	{
		return $docs;
	}

	$request = array('ids' => array_values(array_unique($ids)));

	$resp = $elastic->send('POST', '_mget?_source=' . implode(',', $fields), json_encode($request));

	if ($resp[0] == 200)
	{
		foreach ($resp[1]->docs as $doc)
		{
			if ($doc->found)
			{
				$docs[$doc->_id] = $doc->_source;
			}
		}
	}

	return $docs;
}

//----------------------------------------------------------------------------------------
// A matching page: label, position in the item, thumbnail, and the highlighted text.
// The highlighter has HTML-escaped the OCR, so text is safe to show as HTML.
function page_to_jsonld($hit)
{
	$source = $hit->_source;

	$page = new stdclass;
	$page->id   = 'https://www.biodiversitylibrary.org/page/' . id_number($hit->_id);
	$page->type = 'CreativeWork';

	if (isset($source->name))      { $page->name = $source->name; }
	if (isset($source->seq))       { $page->position = $source->seq; }
	if (isset($source->thumbnail)) { $page->thumbnailUrl = $source->thumbnail; }

	if (isset($hit->highlight->text))
	{
		$page->text = $hit->highlight->text;
	}

	return $page;
}

//----------------------------------------------------------------------------------------
// The titles an item belongs to, e.g. a monograph and the series it is in.
function titles_to_jsonld($titleids, $docs)
{
	$titles = array();

	foreach ($titleids as $id)
	{
		$title = new stdclass;
		$title->id   = 'https://www.biodiversitylibrary.org/bibliography/' . id_number($id);
		$title->type = 'CreativeWork';

		if (isset($docs[$id]->name))
		{
			$title->name = $docs[$id]->name;
		}

		$titles[] = $title;
	}

	return $titles;
}

//----------------------------------------------------------------------------------------
// A title's identifiers as JSON-LD: those that resolve go in sameAs, ISSN and ISBN in
// their own properties (issn is only defined for serials), and the rest in identifier.
function title_identifiers_to_jsonld($work, $title)
{
	$same_as = array();

	if (isset($title->doi))
	{
		$same_as[] = 'https://doi.org/' . $title->doi;
	}

	if (isset($title->identifiers))
	{
		foreach ($title->identifiers as $identifier)
		{
			list($name, $value) = explode(':', $identifier, 2);

			if ($name == 'oclc')
			{
				$same_as[] = 'https://www.worldcat.org/oclc/' . $value;
			}
			elseif ($name == 'wikidata')
			{
				$same_as[] = 'http://www.wikidata.org/entity/' . $value;
			}
			elseif (in_array($name, array('issn', 'eissn', 'issn-l')) && $work->type == 'Periodical')
			{
				// the linking ISSN is often the same as the ISSN
				if (!isset($work->issn) || !in_array($value, $work->issn))
				{
					$work->issn[] = $value;
				}
			}
			elseif ($name == 'isbn' && $work->type == 'Book')
			{
				$work->isbn[] = $value;
			}
			else
			{
				$property = new stdclass;
				$property->type = 'PropertyValue';
				$property->propertyID = $name;
				$property->value = $value;
				$work->identifier[] = $property;
			}
		}
	}

	if (count($same_as) > 0)
	{
		$work->sameAs = $same_as;
	}
}

//----------------------------------------------------------------------------------------
// The fields of a title document that title_to_jsonld() uses.
function title_fields()
{
	return array('name', 'fullname', 'authors', 'tags', 'language', 'subjects', 'identifiers', 'doi', 'year', 'end_year', 'thumbnail');
}

//----------------------------------------------------------------------------------------
// A title document as JSON-LD, without its items: a Book or Periodical. A serial's years
// are startDate and endDate; schema.org has no such terms for a book, so a book has
// only datePublished, its first year.
function title_to_jsonld($id, $title)
{
	$work = new stdclass;
	$work->id   = 'https://www.biodiversitylibrary.org/bibliography/' . id_number($id);
	$work->type = isset($title->tags) ? $title->tags[0] : 'Book';

	if (isset($title->name))     { $work->name = $title->name; }
	if (isset($title->fullname)) { $work->alternateName = $title->fullname; }

	// BHL records whether an author is a person, organisation or meeting, but the index
	// keeps only the names, so authors are left untyped
	if (isset($title->authors))
	{
		$work->author = array();
		foreach ($title->authors as $name)
		{
			$work->author[] = (object)array('name' => $name);
		}
	}

	if ($work->type == 'Periodical')
	{
		if (isset($title->year))     { $work->startDate = (string)$title->year; }
		if (isset($title->end_year)) { $work->endDate = (string)$title->end_year; }
	}
	elseif (isset($title->year))
	{
		$work->datePublished = (string)$title->year;
	}

	if (isset($title->language))  { $work->inLanguage = $title->language; }
	if (isset($title->subjects))  { $work->keywords = $title->subjects; }
	if (isset($title->thumbnail)) { $work->thumbnailUrl = $title->thumbnail; }

	title_identifiers_to_jsonld($work, $title);

	return $work;
}

//----------------------------------------------------------------------------------------
// Which of an item's titles a part's journal name refers to. An item can be in a
// monograph and the series it belongs to, e.g. "A systematic study of Flourensia" and
// "Fieldiana", and the part's journal is "Fieldiana. Botany". Prefer a title with the
// same name, then one whose name starts the journal name (or vice versa), else the
// first.
function container_titleid($container, $titleids, $docs)
{
	if (count($titleids) == 0)
	{
		return null;
	}

	$normalise = function ($name) {
		return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($name)));
	};

	$container = $normalise($container);

	$prefix = null;
	foreach ($titleids as $id)
	{
		if (!isset($docs[$id]->name))
		{
			continue;
		}

		$name = $normalise($docs[$id]->name);
		if ($name == $container)
		{
			return $id;
		}
		if (!$prefix && $name != '' && (strpos($container, $name) === 0 || strpos($name, $container) === 0))
		{
			$prefix = $id;
		}
	}

	return $prefix ? $prefix : $titleids[0];
}

//----------------------------------------------------------------------------------------
// A part (article, chapter...) as JSON-LD. Volume and issue are nested as
// isPartOf: PublicationIssue -> PublicationVolume -> Periodical, leaving out levels
// we have no value for.
// What a part or item is about, from its about_path and about_labels (see
// bhlcol/classify.php): each of its lineages as a Taxon (the deepest clade), with its
// ancestors as a chain of parentTaxon, each with its path as identifier, so it can link
// to the taxon browser. New names (see add_taxa_jsonld() in records.php) also go in
// about, but have no identifier.
function about_taxa_jsonld($about_path, $about_labels)
{
	// The lineages are the paths no other path extends
	$leaves = array();
	foreach ($about_path as $path)
	{
		$leaf = true;
		foreach ($about_path as $other)
		{
			if (strpos($other, $path . '/') === 0)
			{
				$leaf = false;
				break;
			}
		}
		if ($leaf)
		{
			$leaves[] = $path;
		}
	}

	$labels = taxon_labels_from_source($about_labels);

	$taxa = array();
	foreach ($leaves as $path)
	{
		$taxa[] = taxon_with_ancestors($path, $labels);
	}

	return $taxa;
}

//----------------------------------------------------------------------------------------
// An article (a BHL part) as JSON-LD; about is what it is about taxonomically, if
// known (see about_taxa_jsonld())
function part_to_jsonld($id, $part, $titleids, $docs)
{
	$work = new stdclass;
	$work->id   = 'https://www.biodiversitylibrary.org/part/' . id_number($id);
	$work->type = 'ScholarlyArticle';

	if ($part)
	{
		if (isset($part->tags) && $part->tags[0] == 'Chapter')
		{
			$work->type = 'Chapter';
		}
		elseif (isset($part->tags) && $part->tags[0] != 'Article')
		{
			$work->type = 'CreativeWork';
		}

		if (isset($part->name)) { $work->name = $part->name; }

		if (isset($part->authors))
		{
			$work->author = array();
			foreach ($part->authors as $name)
			{
				$author = new stdclass;
				$author->type = 'Person';
				$author->name = $name;
				$work->author[] = $author;
			}
		}

		if (isset($part->year))      { $work->datePublished = (string)$part->year; }
		if (isset($part->pages))     { $work->pagination = str_replace('--', '–', $part->pages); }
		if (isset($part->thumbnail)) { $work->thumbnailUrl = $part->thumbnail; }
		if (isset($part->doi))       { $work->sameAs = 'https://doi.org/' . $part->doi; }
		if (isset($part->about_path)) { $work->about = about_taxa_jsonld($part->about_path, isset($part->about_labels) ? $part->about_labels : null); }

		// Container: the journal named on the part, which is one of the BHL titles its
		// item belongs to, or else the item's titles
		if (isset($part->container))
		{
			$container = new stdclass;
			$titleid = container_titleid($part->container, $titleids, $docs);
			if ($titleid)
			{
				$container->id = 'https://www.biodiversitylibrary.org/bibliography/' . id_number($titleid);
			}
			$container->type = 'Periodical';
			$container->name = $part->container;
		}
		else
		{
			$container = titles_to_jsonld($titleids, $docs);
		}

		if (isset($part->volume))
		{
			$volume = new stdclass;
			$volume->type = 'PublicationVolume';
			$volume->volumeNumber = $part->volume;
			$volume->isPartOf = $container;
			$container = $volume;
		}

		if (isset($part->issue))
		{
			$issue = new stdclass;
			$issue->type = 'PublicationIssue';
			$issue->issueNumber = $part->issue;
			$issue->isPartOf = $container;
			$container = $issue;
		}

		$work->isPartOf = $container;
	}

	return $work;
}

//----------------------------------------------------------------------------------------
// An item (a scanned volume) as JSON-LD, named by its first title.
function item_to_jsonld($id, $item, $titleids, $docs)
{
	$work = new stdclass;
	$work->id   = 'https://www.biodiversitylibrary.org/item/' . id_number($id);
	$work->type = 'PublicationVolume';

	$titles = titles_to_jsonld($titleids, $docs);

	if (count($titles) > 0 && isset($titles[0]->name))
	{
		$work->name = $titles[0]->name;
	}

	if ($item)
	{
		if (isset($item->volume))    { $work->volumeNumber = $item->volume; }
		if (isset($item->year))      { $work->datePublished = (string)$item->year; }
		if (isset($item->thumbnail)) { $work->thumbnailUrl = $item->thumbnail; }
		if (isset($item->about_path)) { $work->about = about_taxa_jsonld($item->about_path, isset($item->about_labels) ? $item->about_labels : null); }
	}

	$work->isPartOf = $titles;

	return $work;
}

//----------------------------------------------------------------------------------------
// An area of the map from "west,south,east,north" in decimal degrees, as
// array(west, south, east, north), or null if it is not one. West may be greater than
// east, for an area across the antimeridian.
function parse_bbox($value)
{
	$parts = explode(',', (string)$value);
	if (count($parts) != 4 || !is_numeric($parts[0]) || !is_numeric($parts[1]) || !is_numeric($parts[2]) || !is_numeric($parts[3]))
	{
		return null;
	}

	list($west, $south, $east, $north) = array_map('floatval', $parts);

	// A map zoomed out shows the world more than once
	if ($east - $west >= 360)
	{
		$west = -180;
		$east = 180;
	}
	$wrap = function ($lon) {
		return fmod(fmod($lon + 180, 360) + 360, 360) - 180;
	};
	if ($west != -180 || $east != 180)
	{
		$west = $wrap($west);
		$east = $wrap($east);
	}

	$south = max(-90, min(90, $south));
	$north = max(-90, min(90, $north));

	return $south < $north ? array($west, $south, $east, $north) : null;
}

//----------------------------------------------------------------------------------------
// The query for text search (see search_text()), and for the map (see map_grid()):
// pages with the words of $q, and, with $bbox, a point in that area, and, with $taxon (a
// path, see parse_taxon_path()), about that taxon or one below it, and, with $name_id
// (an accepted CoL ID), naming that taxon by any of its names (name_ids)
function text_query($q, $bbox = null, $taxon = null, $name_id = null)
{
	$query = array(
		'bool' => array(
			'filter' => array(
				array('term' => array('type' => 'page')),
			),
		)
	);

	if (trim($q) != '')
	{
		$query['bool']['must'] = array(
			'match' => array('text' => array('query' => $q, 'minimum_should_match' => '3<75%'))
		);
		$query['bool']['should'] = array(
			'match_phrase' => array('text' => array('query' => $q, 'slop' => 3, 'boost' => 3))
		);
	}

	if ($bbox)
	{
		$query['bool']['filter'][] = array('geo_bounding_box' => array('locations' => array(
			'top_left'     => array('lat' => $bbox[3], 'lon' => $bbox[0]),
			'bottom_right' => array('lat' => $bbox[1], 'lon' => $bbox[2]),
		)));
	}

	if ($taxon)
	{
		$query['bool']['filter'][] = array('term' => array('about_path' => $taxon));
	}

	if ($name_id)
	{
		$query['bool']['filter'][] = array('term' => array('name_ids' => $name_id));
	}

	return $query;
}

//----------------------------------------------------------------------------------------
// The points in page text in an area, for a map at zoom level $zoom, as a GeoJSON
// FeatureCollection: map tiles (geotile_grid) two levels finer than the map, each a
// Point at the middle of its points, with count the pages with a point in it, and tile
// its z/x/y. With $q, only pages with those words. foreign members say how many pages
// there are in all.
function map_grid($q, $bbox, $zoom)
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	$precision = max(0, min(29, (int)$zoom + 2));

	$grid = array(
		'field'     => 'locations',
		'precision' => $precision,
		'size'      => 10000,
	);
	if ($bbox)
	{
		// Only points in the area, not every point of a page with one there
		$grid['bounds'] = array(
			'top_left'     => array('lat' => $bbox[3], 'lon' => $bbox[0]),
			'bottom_right' => array('lat' => $bbox[1], 'lon' => $bbox[2]),
		);
	}

	$query = array(
		'size'  => 0,
		'query' => text_query($q, $bbox ? $bbox : array(-180, -90, 180, 90)),
		'aggs'  => array(
			'tiles' => array(
				'geotile_grid' => $grid,
				'aggs' => array('middle' => array('geo_centroid' => array('field' => 'locations'))),
			),
		),
		'track_total_hits' => true,
	);

	$resp = $elastic->send('POST', '_search', json_encode($query));

	if ($resp[0] != 200)
	{
		throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
	}

	$collection = new stdclass;
	$collection->type = 'FeatureCollection';
	$collection->pages = $resp[1]->hits->total->value;
	$collection->features = array();

	foreach ($resp[1]->aggregations->tiles->buckets as $bucket)
	{
		$collection->features[] = (object)array(
			'type'       => 'Feature',
			'geometry'   => (object)array(
				'type'        => 'Point',
				'coordinates' => array(round($bucket->middle->location->lon, 5), round($bucket->middle->location->lat, 5)),
			),
			'properties' => (object)array('count' => $bucket->doc_count, 'tile' => $bucket->key),
		);
	}

	return $collection;
}

//----------------------------------------------------------------------------------------
// Search page text. A page matches if it has all the words of a query of up to three
// words (e.g. a binomial), or 75% of the words of a longer one (e.g. a citation, where
// OCR errors and line breaks lose some words). Pages with the words as a phrase, allowing
// up to three words' movement, rank first.
//
// Pages are collapsed into one result per article (or item, for pages not in an
// article), ranked by their best page.
//
// Returns an ItemList; numberOfItems is the (approximate) number of groups, and each
// ListItem's position counts from 1 across all pages of results.
//
// Each article or item is itself also an ItemList of its matching pages (as nested
// OfferCatalogs are in schema.org's examples): numberOfItems is how many of its pages
// matched, and itemListElement holds the best $pages of them, ranked, with scores. Up to
// 100 pages per result (Elasticsearch's index.max_inner_result_window).
//
// With $bbox (see parse_bbox()), only pages with a point (a latitude and longitude pair
// in their text, see geotag.php) in that area; $q can then be empty, for all of them,
// newest first. Likewise with $taxon (see parse_taxon_path()), only pages about that
// taxon or one below it, and with $name_id (an accepted CoL ID), only pages naming that
// taxon, by its accepted name or a synonym.
function search_text($q, $from = 0, $size = 20, $pages_per_result = 3, $bbox = null, $taxon = null, $name_id = null)
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	$pages_per_result = max(1, min(100, $pages_per_result));

	$query = array(
		'from' => $from,
		'size' => $size,
		'query' => text_query($q, $bbox, $taxon, $name_id),
		'_source' => false,
		'collapse' => array(
			'field' => 'group',
			'inner_hits' => array(
				'name' => 'pages',
				'size' => $pages_per_result,
				'_source' => array('titleid', 'name', 'seq', 'thumbnail'),
				'highlight' => array(
					'encoder' => 'html',
					'pre_tags' => array('<em>'),
					'post_tags' => array('</em>'),
					'fields' => array('text' => array('fragment_size' => 150, 'number_of_fragments' => 2)),
				),
			),
		),
		'aggs' => array(
			'groups' => array('cardinality' => array('field' => 'group')),
		),
	);

	// Without words to rank by, newest first
	if (trim($q) == '')
	{
		$query['sort'] = array(array('year' => array('order' => 'desc', 'missing' => '_last')));
	}

	$resp = $elastic->send('POST', '_search', json_encode($query));

	if ($resp[0] != 200)
	{
		throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
	}

	$hits = $resp[1]->hits->hits;

	// The part or item each group is, and the titles of the items
	$ids = array();
	foreach ($hits as $hit)
	{
		$ids[] = $hit->fields->group[0];
		$first = $hit->inner_hits->pages->hits->hits[0]->_source;
		if (isset($first->titleid))
		{
			$ids = array_merge($ids, $first->titleid);
		}
	}

	$docs = fetch_docs($elastic, $ids,
		array('name', 'authors', 'container', 'tags', 'volume', 'issue', 'year', 'pages', 'doi', 'thumbnail', 'about_path', 'about_labels'));

	$list = new stdclass;
	$list->{'@context'} = create_context();
	$list->type = 'ItemList';
	if (trim($q) != '')
	{
		$list->name = 'Search results for "' . $q . '"';
	}
	else
	{
		$list->name = $name_id ? 'Pages naming a taxon' : ($taxon ? 'Pages about a taxon' : 'Pages with points in an area');
	}
	$list->numberOfItems = $resp[1]->aggregations->groups->value;
	$list->itemListElement = array();

	foreach ($hits as $i => $hit)
	{
		$group    = $hit->fields->group[0];
		$doc      = isset($docs[$group]) ? $docs[$group] : null;
		$pages    = $hit->inner_hits->pages->hits->hits;
		$titleids = isset($pages[0]->_source->titleid) ? $pages[0]->_source->titleid : array();

		$work = (strpos($group, 'part_') === 0)
			? part_to_jsonld($group, $doc, $titleids, $docs)
			: item_to_jsonld($group, $doc, $titleids, $docs);

		$work->type = array($work->type, 'ItemList');
		$work->numberOfItems = $hit->inner_hits->pages->hits->total->value;
		$work->itemListElement = array();

		foreach ($pages as $j => $page)
		{
			$page_element = new stdclass;
			$page_element->type = 'ListItem';
			$page_element->position = $j + 1;
			$page_element->resultScore = $page->_score;
			$page_element->item = page_to_jsonld($page);

			$work->itemListElement[] = $page_element;
		}

		$element = new stdclass;
		$element->type = 'ListItem';
		$element->position = $from + $i + 1;
		$element->resultScore = $hit->_score;
		$element->item = $work;

		$list->itemListElement[] = $element;
	}

	return $list;
}

//----------------------------------------------------------------------------------------
// The query for article search, shared with reconciliation (which checks each hit, so
// can ask for fewer of the words to match).
function article_query($q, $minimum_should_match = '3<75%')
{
	return array(
		'bool' => array(
			'filter' => array(
				'term' => array('type' => 'part')
			),
			'must' => array(
				'match' => array('citation' => array('query' => $q, 'minimum_should_match' => $minimum_should_match))
			),
			'should' => array(
				'match_phrase' => array('name' => array('query' => $q, 'slop' => 3, 'boost' => 2))
			),
		)
	);
}

//----------------------------------------------------------------------------------------
// Search article metadata (not page text), e.g. to see whether a paper is in BHL. The
// query is matched against each part's citation string (authors, year, title, journal,
// volume, pages), with the same rule as text search: every word of a short query, 75%
// of a longer one, so a pasted citation still matches if it differs in a few words.
// Parts whose title contains the query as a phrase rank first.
//
// Returns an ItemList of articles (ScholarlyArticle, Chapter or CreativeWork).
function search_articles($q, $from = 0, $size = 20)
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	$query = array(
		'from' => $from,
		'size' => $size,
		'track_total_hits' => true,
		'query' => article_query($q),
		'_source' => array('titleid', 'name', 'authors', 'container', 'tags', 'volume', 'issue', 'year', 'pages', 'doi', 'thumbnail', 'about_path', 'about_labels'),
	);

	$resp = $elastic->send('POST', '_search', json_encode($query));

	if ($resp[0] != 200)
	{
		throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
	}

	$hits = $resp[1]->hits->hits;

	// Title names, for parts with no journal name of their own
	$ids = array();
	foreach ($hits as $hit)
	{
		if (isset($hit->_source->titleid))
		{
			$ids = array_merge($ids, $hit->_source->titleid);
		}
	}
	$docs = fetch_docs($elastic, $ids, array('name'));

	$list = new stdclass;
	$list->{'@context'} = create_context();
	$list->type = 'ItemList';
	$list->name = 'Articles matching "' . $q . '"';
	$list->numberOfItems = $resp[1]->hits->total->value;
	$list->itemListElement = array();

	foreach ($hits as $i => $hit)
	{
		$titleids = isset($hit->_source->titleid) ? $hit->_source->titleid : array();

		$element = new stdclass;
		$element->type = 'ListItem';
		$element->position = $from + $i + 1;
		$element->resultScore = $hit->_score;
		$element->item = part_to_jsonld($hit->_id, $hit->_source, $titleids, $docs);

		$list->itemListElement[] = $element;
	}

	return $list;
}

//----------------------------------------------------------------------------------------
// What titles can be filtered and counted by: the URL parameter, its label, the field,
// and how many of the most frequent values to count. Decades are all counted, in order.
function title_facets()
{
	return array(
		'decade'   => array('label' => 'Decade',               'field' => 'decades',          'size' => 100),
		'kind'     => array('label' => 'Kind',                 'field' => 'tags',             'size' => 10),
		'language' => array('label' => 'Language',             'field' => 'language',         'size' => 10),
		'library'  => array('label' => 'Contributing library', 'field' => 'institutions',     'size' => 10),
		'subject'  => array('label' => 'Subject',              'field' => 'subjects.keyword', 'size' => 15),
	);
}

//----------------------------------------------------------------------------------------
// A facet value as people read it: "1890s", "Journal or serial", "French".
function facet_value_label($facet, $value)
{
	switch ($facet)
	{
		case 'decade':
			return $value . 's';
		case 'kind':
			return $value == 'Periodical' ? 'Journal or serial' : $value;
		case 'language':
			return language_name($value);
		default:
			return (string)$value;
	}
}

//----------------------------------------------------------------------------------------
// Facet filters from request parameters ($_GET), ignoring empty and unknown ones.
function title_filters($params)
{
	$filters = array();
	foreach (title_facets() as $key => $facet)
	{
		if (isset($params[$key]) && is_string($params[$key]) && trim($params[$key]) != '')
		{
			$filters[$key] = $key == 'decade' ? (int)$params[$key] : trim($params[$key]);
		}
	}
	return $filters;
}

//----------------------------------------------------------------------------------------
// URL of the titles list for a text filter and facet filters.
function titles_url($q, $filters)
{
	global $config;

	$params = array('type' => 'titles');
	if ($q != '')
	{
		$params['q'] = $q;
	}
	foreach (title_facets() as $key => $facet)
	{
		if (isset($filters[$key]))
		{
			$params[$key] = $filters[$key];
		}
	}

	return $config['web_root'] . '?' . http_build_query($params);
}

//----------------------------------------------------------------------------------------
// Browse and search the catalogue: titles (books and journals), in order of name, with
// counts for each facet (see title_facets()) over all the titles that match, not just
// the ones returned.
//
// $q is an optional text filter, matched against name, full title, authors and
// subjects together, so "Hampson Lepidoptera" finds a title by Hampson about
// Lepidoptera; all words of a short query must match, 75% of a longer one. A title also
// matches if one field has all the words, the last as a prefix, so the list narrows as
// someone types. Names sort ignoring case and accents. A query of
// the form "issn:0374-5481" (or oclc:, isbn:, wikidata: and the other names in
// title_identifier_names()) finds titles by identifier instead.
//
// $filters maps facet parameters to one value each, e.g. array('decade' => 1890); all
// must match.
//
// Returns an ItemList of titles (Book or Periodical). Each facet is in hasPart: an
// ItemList (identifier is its parameter) of the subsets of these titles with each value,
// each itself an ItemList with name, numberOfItems and the url that lists it;
// identifier is the value as given in the url. The list, facets and subsets are also
// Collections (CreativeWorks), as schema.org only allows hasPart on CreativeWorks, and
// a subset of a set of titles is part of it.
function search_titles($q, $from = 0, $size = 20, $filters = array())
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	$facets = title_facets();

	$filter = array(array('term' => array('type' => 'title')));
	foreach ($filters as $key => $value)
	{
		if (isset($facets[$key]))
		{
			$filter[] = array('term' => array($facets[$key]['field'] => $value));
		}
	}

	$must = array();
	$q = trim($q);

	if (preg_match('/^([a-z-]+):\s*(\S+)$/i', $q, $m)
		&& in_array(strtolower($m[1]), title_identifier_names()))
	{
		$filter[] = array('term' => array('identifiers' => strtolower($m[1]) . ':' . $m[2]));
	}
	elseif ($q != '')
	{
		// Words across fields, or all the words in one field with the last one as a
		// prefix, so the list narrows as someone types ("entomolog")
		$fields = array('name^3', 'fullname^2', 'authors', 'subjects');
		$must[] = array(
			'bool' => array(
				'should' => array(
					array('multi_match' => array('query' => $q, 'type' => 'cross_fields', 'fields' => $fields, 'minimum_should_match' => '3<75%')),
					array('multi_match' => array('query' => $q, 'type' => 'bool_prefix', 'fields' => $fields, 'operator' => 'and')),
				),
				'minimum_should_match' => 1,
			)
		);
	}

	$aggs = array();
	foreach ($facets as $key => $facet)
	{
		$aggs[$key] = array('terms' => array('field' => $facet['field'], 'size' => $facet['size']));
		if ($key == 'decade')
		{
			$aggs[$key]['terms']['order'] = array('_key' => 'asc');
		}
	}

	$request = array(
		'from' => $from,
		'size' => $size,
		'track_total_hits' => true,
		'query' => array('bool' => array('filter' => $filter, 'must' => $must)),
		'sort' => array(array('name.sort' => 'asc'), array('id' => 'asc')),
		'aggs' => $aggs,
		'_source' => title_fields(),
	);

	$resp = $elastic->send('POST', '_search', json_encode($request));

	if ($resp[0] != 200)
	{
		throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
	}

	$list = new stdclass;
	$list->{'@context'} = create_context();
	$list->type = array('ItemList', 'Collection');
	$list->name = $q != '' ? 'Titles matching "' . $q . '"' : 'Titles';
	$list->url = titles_url($q, $filters);
	$list->numberOfItems = $resp[1]->hits->total->value;
	$list->itemListElement = array();

	foreach ($resp[1]->hits->hits as $i => $hit)
	{
		$element = new stdclass;
		$element->type = 'ListItem';
		$element->position = $from + $i + 1;
		$element->item = title_to_jsonld($hit->_id, $hit->_source);

		$list->itemListElement[] = $element;
	}

	// Facets
	$list->hasPart = array();
	foreach ($facets as $key => $facet)
	{
		$part = new stdclass;
		$part->type = array('ItemList', 'Collection');
		$part->identifier = $key;
		$part->name = $facet['label'];
		$part->itemListElement = array();

		foreach ($resp[1]->aggregations->{$key}->buckets as $bucket)
		{
			$subset = new stdclass;
			$subset->type = array('ItemList', 'Collection');
			$subset->identifier = (string)$bucket->key;
			$subset->name = facet_value_label($key, $bucket->key);
			$subset->numberOfItems = $bucket->doc_count;
			$subset->url = titles_url($q, array_merge($filters, array($key => $bucket->key)));

			$part->itemListElement[] = $subset;
		}

		$part->numberOfItems = count($part->itemListElement);
		$list->hasPart[] = $part;
	}

	return $list;
}

//----------------------------------------------------------------------------------------
// A taxon path from a URL parameter: CoL IDs from the root joined by "/", as in pages'
// about_path (see bhlcol/classify.php), e.g. "CS5HF/N/CH2". null for anything else,
// which means the top of the tree.
function parse_taxon_path($value)
{
	$value = trim((string)$value, " /");

	return preg_match('/^[A-Za-z0-9]+(\/[A-Za-z0-9]+)*$/', $value) ? $value : null;
}

//----------------------------------------------------------------------------------------
// Labels for taxa from a document's about_labels (see bhlcol/classify.php), as ID =>
// array(name, rank). The website labels paths from these, never from col.db, which is
// for the pipeline only.
function taxon_labels_from_source($about_labels, $labels = array())
{
	foreach ((array)$about_labels as $id => $label)
	{
		$label = (object)$label;
		$labels[(string)$id] = array(isset($label->name) ? $label->name : (string)$id, isset($label->rank) ? $label->rank : '');
	}

	return $labels;
}

//----------------------------------------------------------------------------------------
// A taxon as JSON-LD: a schema.org Taxon named and ranked as in CoL, its id the CoL page,
// identifier its path (what browsing and api.php?taxon= take). A taxon with no label is
// named by its ID.
function taxon_to_jsonld($path, $labels)
{
	$ids = explode('/', $path);
	$id  = end($ids);

	$taxon = new stdclass;
	$taxon->id         = 'https://www.catalogueoflife.org/data/taxon/' . $id;
	$taxon->type       = 'Taxon';
	$taxon->identifier = $path;
	$taxon->name       = isset($labels[$id]) ? $labels[$id][0] : $id;
	if (isset($labels[$id]) && $labels[$id][1] != '')
	{
		$taxon->taxonRank = $labels[$id][1];
	}

	return $taxon;
}

//----------------------------------------------------------------------------------------
// The taxon at $path with its ancestors as a chain of parentTaxon, nearest first (as
// schema.org's parentTaxon is the direct parent)
function taxon_with_ancestors($path, $labels)
{
	$parts = explode('/', $path);
	$taxon = taxon_to_jsonld($path, $labels);

	$child = $taxon;
	for ($i = count($parts) - 1; $i > 0; $i--)
	{
		$child->parentTaxon = taxon_to_jsonld(implode('/', array_slice($parts, 0, $i)), $labels);
		$child = $child->parentTaxon;
	}

	return $taxon;
}

//----------------------------------------------------------------------------------------
// A place in the taxonomic tree of what pages are about (see bhlcol/classify.php): the
// taxon at $path (or, with no path, the top of the tree), its ancestors (parentTaxon,
// nearest first; each has its own), and its children that pages are about, with counts
// (childTaxon, most pages first). Only branches with pages are in the tree, so this
// needs nothing but the index: the names come from the about_labels of a page about
// the taxon, and of one page about each child.
//
// The taxon and each child is also an ItemList whose numberOfItems is the number of
// pages about it (at it or below). A page can be about more than one child, and about
// the taxon itself and none of its children, so the children's counts need not add up
// to the taxon's. With $q, only pages with those words count.
function taxon_node($q, $path, $max_children = 200)
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	// Paths are letters, digits and "/" (see parse_taxon_path()), none special in a
	// regular expression
	$include = $path ? $path . '/[^/]+' : '[^/]+';

	$query = array(
		'size'    => $path ? 1 : 0,
		'_source' => array('about_labels'),
		'query'   => text_query($q, null, $path),
		'aggs'    => array(
			'children' => array(
				'terms' => array('field' => 'about_path', 'include' => $include, 'size' => $max_children),
				'aggs'  => array('label' => array('top_hits' => array('size' => 1, '_source' => array('about_labels')))),
			),
		),
		'track_total_hits' => true,
	);

	// At the top, count only pages that have a classification
	if (!$path)
	{
		$query['query']['bool']['filter'][] = array('exists' => array('field' => 'about_path'));
	}

	$resp = $elastic->send('POST', '_search', json_encode($query));

	if ($resp[0] != 200)
	{
		throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
	}

	$buckets = $resp[1]->aggregations->children->buckets;

	// Names and ranks for the path (from a page about the taxon) and the children (from
	// a page about each)
	$labels = array();
	foreach ($resp[1]->hits->hits as $hit)
	{
		$labels = taxon_labels_from_source(isset($hit->_source->about_labels) ? $hit->_source->about_labels : null, $labels);
	}
	foreach ($buckets as $bucket)
	{
		foreach ($bucket->label->hits->hits as $hit)
		{
			$labels = taxon_labels_from_source(isset($hit->_source->about_labels) ? $hit->_source->about_labels : null, $labels);
		}
	}

	if ($path)
	{
		$node = taxon_with_ancestors($path, $labels);
	}
	else
	{
		$node = new stdclass;
		$node->type = 'Taxon';
		$node->name = 'All taxa';
	}
	$node->type = array($node->type, 'ItemList');
	$node->numberOfItems = $resp[1]->hits->total->value;

	$node->childTaxon = array();
	foreach ($buckets as $bucket)
	{
		$child = taxon_to_jsonld($bucket->key, $labels);
		$child->type = array($child->type, 'ItemList');
		$child->numberOfItems = $bucket->doc_count;
		$node->childTaxon[] = $child;
	}

	return $node;
}

//----------------------------------------------------------------------------------------
// Pages about a taxon (at $path or below; see taxon_node()), grouped into articles and
// volumes as for text search, with the taxon and its place in the tree as the list's
// about. $q narrows them to pages with those words. With $mentions, instead the pages
// naming the taxon itself, by its accepted name or any synonym (name_ids), whatever
// they are about; names are matched to species and genera far more than to higher
// taxa, so this suits those.
function search_taxon($path, $q = '', $from = 0, $size = 20, $pages_per_result = 3, $mentions = false)
{
	if ($path && $mentions)
	{
		$ids = explode('/', $path);
		$list = search_text($q, $from, $size, $pages_per_result, null, null, end($ids));
	}
	else
	{
		$list = search_text($q, $from, $size, $pages_per_result, null, $path);
	}

	if (!$path)
	{
		// search_text() with no words and no taxon would list every page
		$list->numberOfItems = 0;
		$list->itemListElement = array();
	}

	// Also a Collection (a CreativeWork), which schema.org allows an about, as the title
	// browser's lists are
	$list->type  = array('ItemList', 'Collection');
	$list->about = taxon_node($q, $path);

	return $list;
}

//----------------------------------------------------------------------------------------
// The documents for a scientific name printed in BHL (type "name", see name_document() in
// bhlcol/classify.php), matched ignoring case and accents: usually one, more if the
// name is printed with different capitals
function name_records($name)
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	$resp = $elastic->send('POST', '_search', json_encode(array(
		'size'    => 10,
		'_source' => array('name', 'name_ids', 'about_labels', 'usages'),
		'query'   => array('bool' => array('filter' => array(
			array('term' => array('type' => 'name')),
			array('term' => array('name.sort' => trim($name))),
		))),
	)));

	if ($resp[0] != 200)
	{
		throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
	}

	$records = array();
	foreach ($resp[1]->hits->hits as $hit)
	{
		$records[] = $hit->_source;
	}

	return $records;
}

//----------------------------------------------------------------------------------------
// The taxa a printed name can be, from its documents (see name_records()), as path =>
// the accepted taxon with its ancestors (see taxon_with_ancestors()). If the name is not
// the accepted name (a synonym), the taxon's alternateName is the name as CoL spells it
// and its description says what it is, e.g. "Pinna pectinata is a synonym of Atrina
// pectinata".
function taxa_for_printed_name($records)
{
	$result = array();

	foreach ($records as $record)
	{
		$labels = taxon_labels_from_source(isset($record->about_labels) ? $record->about_labels : null);

		foreach ($record->usages as $usage)
		{
			if (isset($result[$usage->path]))
			{
				continue;
			}

			$taxon = taxon_with_ancestors($usage->path, $labels);

			if ($usage->id != $usage->accepted_id)
			{
				$taxon->alternateName = $usage->name;
				$taxon->description = $usage->name . ' is ' . (preg_match('/^[aeiou]/', $usage->status) ? 'an ' : 'a ')
					. $usage->status . ' of ' . $taxon->name;
			}

			$result[$usage->path] = $taxon;
		}
	}

	return $result;
}

//----------------------------------------------------------------------------------------
// The taxa called $name, for going to a taxon by name: path => the taxon with its
// ancestors (see taxon_with_ancestors()). First as a name printed in BHL, which may be
// a synonym (see taxa_for_printed_name()); failing that, as a name on pages' lineages
// (see taxon_paths_from_lineages()). From the index alone. A homonym (Morus the bird
// and the plant) gives a path for each.
function taxon_paths_for_name($name)
{
	$result = taxa_for_printed_name(name_records($name));

	return count($result) > 0 ? $result : taxon_paths_from_lineages($name);
}

//----------------------------------------------------------------------------------------
// What the Catalogue of Life makes of a name printed in BHL, as JSON-LD: an ItemList
// (named by the name) of the taxa it can be, each the accepted Taxon with its lineage
// (see taxa_for_printed_name()). With $context, a page or part ("page_123", "part_45",
// as in the index), a homonym is narrowed to the taxa it was resolved to there (its
// name_ids), if any. Empty if CoL does not have the name.
function name_to_jsonld($name, $context = '')
{
	global $config;

	$taxa = taxa_for_printed_name(name_records($name));

	if ($context && preg_match('/^(page|part)_\d+$/', $context) && count($taxa) > 1)
	{
		$elastic = new ElasticSearch($config['elastic_options']);
		$docs = fetch_docs($elastic, array($context), array('name_ids'));
		$page_ids = isset($docs[$context]->name_ids) ? $docs[$context]->name_ids : array();

		$on_page = array_filter($taxa, function ($taxon) use ($page_ids) {
			return in_array(basename($taxon->id), $page_ids);
		});
		if (count($on_page) > 0)
		{
			$taxa = $on_page;
		}
	}

	$list = new stdclass;
	$list->{'@context'} = create_context();
	$list->type = 'ItemList';
	$list->name = $name;
	$list->numberOfItems = count($taxa);
	$list->itemListElement = array();

	$position = 1;
	foreach ($taxa as $taxon)
	{
		$list->itemListElement[] = (object)array('type' => 'ListItem', 'position' => $position++, 'item' => $taxon);
	}

	return $list;
}

//----------------------------------------------------------------------------------------
// The taxa called $name (ignoring case and accents) that pages are about, as path =>
// the taxon with its ancestors (see taxon_with_ancestors()), for taxa that are not
// printed in any page's text but are on lineages (a family, say). From the index alone: pages whose about_names has the name, then, in their
// about_labels, the ID with that name, and its path in their about_path. A homonym
// (Morus the bird and the plant) gives one path for each that pages are about; each
// round leaves out the paths already found, so a rarer homonym is not crowded out.
// Only accepted names are on paths, so a synonym finds nothing.
function taxon_paths_from_lineages($name)
{
	global $config;

	$elastic = new ElasticSearch($config['elastic_options']);

	$fold = function ($s) {
		$t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
		return strtolower(trim($t !== false ? $t : $s));
	};
	$wanted = $fold($name);

	$result = array();

	for ($round = 0; $round < 5; $round++)
	{
		$query = array(
			'size'    => 20,
			'_source' => array('about_path', 'about_labels'),
			'query'   => array('bool' => array('filter' => array(array('term' => array('about_names' => $name))))),
		);
		if (count($result) > 0)
		{
			$query['query']['bool']['must_not'] = array(array('terms' => array('about_path' => array_keys($result))));
		}

		$resp = $elastic->send('POST', '_search', json_encode($query));
		if ($resp[0] != 200)
		{
			throw new Exception('Search failed (HTTP ' . $resp[0] . ')');
		}

		$found = false;
		foreach ($resp[1]->hits->hits as $hit)
		{
			$labels = taxon_labels_from_source(isset($hit->_source->about_labels) ? $hit->_source->about_labels : null);
			foreach ($hit->_source->about_path as $path)
			{
				$parts = explode('/', $path);
				$id = end($parts);
				if (!isset($result[$path]) && isset($labels[$id]) && $fold($labels[$id][0]) == $wanted)
				{
					$result[$path] = taxon_with_ancestors($path, $labels);
					$found = true;
				}
			}
		}

		if (!$found)
		{
			break;
		}
	}

	return $result;
}

//----------------------------------------------------------------------------------------
// The kinds of search, as type= in the API. The first is the default. "noun" describes
// what numberOfItems counts, and "one" a single result. Those with "tab" are tabs on
// the web page; titles have the title browser instead.
function search_types()
{
	return array(
		'all'      => array('label' => 'All',      'noun' => 'articles and volumes', 'one' => 'article or volume', 'tab' => true),
		'articles' => array('label' => 'Articles', 'noun' => 'articles',             'one' => 'article',           'tab' => true),
		'titles'   => array('label' => 'Titles',   'noun' => 'titles',               'one' => 'title',             'tab' => false),
	);
}

//----------------------------------------------------------------------------------------
// Run a search of the given type, returning an ItemList.
// $filters only applies to titles (see search_titles()).
function run_search($type, $q, $from = 0, $size = 20, $pages_per_result = 3, $filters = array())
{
	switch ($type)
	{
		case 'articles':
			return search_articles($q, $from, $size);

		case 'titles':
			return search_titles($q, $from, $size, $filters);

		case 'all':
		default:
			return search_text($q, $from, $size, $pages_per_result);
	}
}

?>
