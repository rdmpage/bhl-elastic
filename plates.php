<?php

// Plates of an item and the articles they belong to, for adding plates to articles in
// BioStor (api.php?item=N&plates).
//
// Older volumes often bind plates together, away from the articles they illustrate, and
// BHL rarely puts them in an article. But articles cite their plates ("(Pl. VIII.
// fig. 2)"), so a plate mentioned on an article's pages belongs to that article.
//
// - Plates are the item's pages whose BHL label says so (prefix "Pl.", "Plate", "Tab.",
//   "Taf.", ...), numbered by the label's number (roman or arabic).
// - Mentions are found in the text of every other page. Only numbers of plates in this
//   item count, which drops most citations of plates in other works ("Insects of
//   Georgia, Pl. 94"), though not all: each mention keeps its text, to check.
// - A mention on a page in an article links that plate to that article. A plate can
//   belong to more than one article. Mentions numbered differently from the item's
//   plates (arabic in an item with roman plates) are mostly citations of other works,
//   so they only make possible links (possiblePlates), not rows for BioStor.
//   So do mentions that look like citations (is_citation()), whether of plates in other
//   works or a cross-reference to a plate of another article in this item.
// - Plates usually run in article order: the first article's plates, then the next's,
//   each article's in a block. A mention that breaks this is mostly a citation the
//   check above misses ("Gay, Fauna Chilena, Pl. III", in item 44059) or a
//   cross-reference to another article's plate. So each article keeps one block of
//   plates, the blocks in article order, chosen to keep the most sure mentions
//   (plates_in_sequence()); links left out go to outOfSequence. Some volumes aren't in
//   this order (item 55127), so it's only used if it keeps 80% of sure mentions.
// - An orphan plate is one no article keeps.
// - Modern volumes number each article's plates from 1 (repeatedNumbers). A mention
//   then means the plate with that number in its article, or else the nearest with no
//   other article between; if there is none (often the article's plates have no plate
//   label in BHL) it is an unresolved mention.
// - What this can't settle is returned for a later step (e.g. an LLM): plates nothing
//   mentions, mentions on pages in no article (often an article that is missing, or
//   attached to the wrong pages), illustrations with no plate label, and the item's
//   "List of Illustrations" pages ("Explanation of the plates", which give each plate's
//   figures and the pages they belong to).
//
// The output says what to do first, then what needs checking:
//
//   articles   each article with plates to add: its BioStor id, PartID and pageCount
//              (n, BHL's count of its pages, which may differ from BioStor's), and
//              addPlates, one per plate page not already in the article: the PageID,
//              the plate, and its position in the article's pages. The article's pages
//              are 0 to n-1, so the first plate goes at n, the next at n+1, ..., in
//              order of plate number. Each has how many mentions back it and up to three
//              of them (page and text), to check by eye.
//   toCheck    possiblePlates (links from weak mentions only), outOfSequence (sure
//              links out of article order, with the article that has the plate, if
//              any), orphanPlates (plates no
//              article mentions), mentionsOutsideArticles (often an article that is
//              missing, or attached to the wrong pages), unresolvedMentions,
//              unlabelledIllustrations, and explanations (the item's "List of
//              Illustrations" pages, with their text), for a later step such as an LLM.
//   plateNumbering, plates   how the item numbers its plates (and whether in article
//              order: inArticleOrder, sureMentionsInOrder), and every plate's pages.

require_once (dirname(__FILE__) . '/config.inc.php');
require_once (dirname(__FILE__) . '/elastic.php');

// Words for a plate, in BHL's page labels and in text (case is ignored). Not "T.", which
// labels plates in BHL but is too common in text, and not "Table", which is a table.
define('PLATE_WORDS', 'pl|pls|plate|plates|planche|planches|tab|tabula|tabulae|taf|tafel|tafeln|tav|tavola|tavole|lamina|lámina');

//----------------------------------------------------------------------------------------
// Which family a plate word is in: 'pl' (plate, planche) or 'tab' (tabula, Tafel, tavola,
// lámina). "Pl." and "Tab." are ambiguous: "Pl." is also Plantarum ("Rev. Gen. Pl."),
// and "Tab." a table in modern text, so they only count in items whose plates are
// labelled with a word in their family. The words in full always count.
function plate_family($word)
{
	return preg_match('/^(pl|pls|plate|plates|planche|planches)$/i', $word) ? 'pl' : 'tab';
}

function plate_word_is_full($word)
{
	return mb_strlen($word) > 4 || preg_match('/^(tafel)$/i', $word);
}

//----------------------------------------------------------------------------------------
// The value of a roman numeral, or 0 if it isn't one. All lower case ("iii") is read as
// upper case; otherwise OCR's l and 1 for I ("Pl. Il.", "Pl. X1.") are read as I.
function roman_value($s)
{
	if (preg_match('/^[ivxlc]+$/', $s))
	{
		$s = strtoupper($s);
	}
	elseif (preg_match('/^[IVXLCl1]+$/', $s) && preg_match('/[IVXLC]/', $s))
	{
		$s = strtr($s, array('l' => 'I', '1' => 'I'));
	}
	if ($s == '' || !preg_match('/^(XC|XL|L?X{0,3})(IX|IV|V?I{0,3})$/', $s) && !preg_match('/^C{1,3}(XC|XL|L?X{0,3})(IX|IV|V?I{0,3})$/', $s))
	{
		return 0;
	}
	$values = array('I' => 1, 'V' => 5, 'X' => 10, 'L' => 50, 'C' => 100);
	$n = 0;
	for ($i = 0; $i < strlen($s); $i++)
	{
		$v = $values[$s[$i]];
		$next = $i + 1 < strlen($s) ? $values[$s[$i + 1]] : 0;
		$n += $v < $next ? -$v : $v;
	}
	return $n;
}

//----------------------------------------------------------------------------------------
// A plate number as written: array(number, 'roman' | 'arabic'), or null
function plate_number($s)
{
	$s = trim($s, " .\t");
	if (preg_match('/^\d+$/', $s))
	{
		return array((int)$s, 'arabic');
	}
	$n = roman_value($s);
	return $n > 0 ? array($n, 'roman') : null;
}

//----------------------------------------------------------------------------------------
// Whether the plate mention at $offset in $text cites a plate (in another work, or this
// one) rather than says what an article's plate shows: its sentence, before it, has a
// volume, page or year ("De Geer, Mém. iii. 254, pl. 14", "Trans. Ent. Soc. vol. i.
// p. 178, pl. xvi"). Not if it follows "(" or "see" ("Sp. 2. Hyleus versicolor. (Pl.
// VIII. fig. 4.)"). Or a year follows it ("Rev. Gen. Pl. 2 (1891) 812").
function is_citation($text, $offset, $length)
{
	if (preg_match('/^\s*[.,]?\s*\(?\s*(1[6-9]\d\d|20\d\d)\b/u', substr($text, $offset + $length, 20)))
	{
		return true;
	}

	$before = substr($text, max(0, $offset - 40), min($offset, 40));
	// Only the mention's own sentence: up to a full stop and a capital, or a full stop
	// just before the mention if it starts a sentence itself ("PLATES. PLATE V.", but
	// not "p. 339. pl. XIV")
	$starts = ctype_upper(substr($text, $offset, 1));
	$before = preg_replace($starts ? '/^.*[.!?:;]\s+(?=[A-Z]|$)/su' : '/^.*[.!?:;]\s+(?=[A-Z])/su', '', $before);
	if (preg_match('/(\(|\b(see|See|cf\.))\s*$/u', $before))
	{
		return false;
	}
	return (bool)preg_match('/\d|\b(vol|tom|pp?|pag|t|ser)\.|\b[ivxlc]+\.\s/iu', $before);
}

//----------------------------------------------------------------------------------------
// The plates cited in a page's text: each with its number, the text around it, and
// where it is (byte offset). "Pls. III-V" and "Plates III and IV" give each plate.
function plate_mentions($text)
{
	$mentions = array();

	$number = '(?:[IVXLCl1]{1,8}|\d{1,3})\b';
	$pattern = '/\b(' . PLATE_WORDS . ')\b\.?\s*(' . $number . '(?:\s*(?:,|&|and|et|und|y|[-–—]|to)\s*' . $number . ')*)/iu';

	if (!preg_match_all($pattern, $text, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE))
	{
		return $mentions;
	}

	foreach ($m as $match)
	{
		$whole  = $match[0][0];
		$offset = $match[0][1];

		$word = $match[1][0];
		$list = $match[2][0];

		// "PLATE X, I TAKE the opportunity": a list can't end with the pronoun I
		if (preg_match('/^(.+?)\s*(?:,|&|and)\s*I$/u', $list, $short)
			&& preg_match('/^\s+\p{Lu}/u', substr($text, $offset + strlen($whole), 3)))
		{
			$whole = substr($whole, 0, strlen($whole) - (strlen($list) - strlen($short[1])));
			$list = $short[1];
		}

		// The numbers, and ranges between them
		preg_match_all('/(' . $number . ')|([-–—]|to)/iu', $list, $parts, PREG_SET_ORDER);
		$numbers = array();
		$style   = null;
		$range   = false;
		foreach ($parts as $p)
		{
			if (isset($p[2]) && $p[2] !== '')
			{
				$range = true;
				continue;
			}
			$n = plate_number($p[1]);
			if (!$n)
			{
				continue;
			}
			if ($range && count($numbers) > 0 && $n[0] > end($numbers) && $n[0] - end($numbers) < 20)
			{
				for ($i = end($numbers) + 1; $i <= $n[0]; $i++)
				{
					$numbers[] = $i;
				}
			}
			else
			{
				$numbers[] = $n[0];
			}
			$style = $style ? $style : $n[1];
			$range = false;
		}

		$start = max(0, $offset - 60);
		$context = substr($text, $start, $offset - $start + strlen($whole) + 40);
		$context = trim(preg_replace('/\s+/u', ' ', mb_convert_encoding($context, 'UTF-8', 'UTF-8')));

		foreach (array_unique($numbers) as $n)
		{
			$mentions[] = array('number' => $n, 'style' => $style, 'word' => $word,
				'citation' => is_citation($text, $offset, strlen($whole)),
				'text' => $context, 'offset' => $offset);
		}
	}

	return $mentions;
}

//----------------------------------------------------------------------------------------
// The text of pages, by PageID, from the index
function pages_text($pageids)
{
	global $config;

	$text = array();
	$elastic = new ElasticSearch($config['elastic_options']);

	foreach (array_chunk($pageids, 500) as $chunk)
	{
		$ids = array_map(function ($id) { return 'page_' . $id; }, $chunk);
		$resp = $elastic->send('POST', '_mget?_source=text', json_encode(array('ids' => $ids)));
		if ($resp[0] != 200 || !isset($resp[1]->docs))
		{
			throw new Exception('Could not get page text (HTTP ' . $resp[0] . ')');
		}
		foreach ($resp[1]->docs as $doc)
		{
			if (!empty($doc->found) && isset($doc->_source->text))
			{
				$text[(int)substr($doc->_id, 5)] = $doc->_source->text;
			}
		}
	}

	return $text;
}

//----------------------------------------------------------------------------------------
// Which plates each article keeps (PartID => plate id => true), given its links
// (PartID => plate id => mentions), the articles' spans (PartID => [first, last]
// sequence) and how many plates there are (ids 1..$n, in the order they are in the
// item). Each article keeps one block of plate ids, the blocks in the order of the
// articles, chosen to keep the most sure mentions; a plate in a block that the article
// has no sure mention of costs PLATE_GAP. A dynamic programme over articles and plates.
define('PLATE_GAP', 2);
define('IN_ORDER', 0.8);

function plates_in_sequence($links, $span, $n)
{
	$order = array();
	foreach ($links as $partid => $by_plate)
	{
		if (isset($span[$partid]))
		{
			$order[] = $partid;
		}
	}
	usort($order, function ($a, $b) use ($span) {
		return $span[$a][0] - $span[$b][0] ?: $span[$a][1] - $span[$b][1] ?: $a - $b;
	});

	// For each article, prefix sums of what each plate is worth: its sure mentions, or
	// -PLATE_GAP if none
	$sum = array();
	foreach ($order as $i => $partid)
	{
		$sum[$i] = array(0);
		for ($id = 1; $id <= $n; $id++)
		{
			$score = 0;
			if (isset($links[$partid][$id]))
			{
				foreach ($links[$partid][$id] as $m)
				{
					$score += ($m['styleMatches'] && !$m['citation']) ? 1 : 0;
				}
			}
			$sum[$i][$id] = $sum[$i][$id - 1] + ($score > 0 ? $score : -PLATE_GAP);
		}
	}

	// best[i][p]: the most the first i articles can keep using plates 1..p
	$best = array(array_fill(0, $n + 1, 0));
	$choice = array();
	foreach ($order as $i => $partid)
	{
		$row = array(0);
		for ($p = 1; $p <= $n; $p++)
		{
			$value = max($row[$p - 1], $best[$i][$p]);
			$pick = null;
			for ($l = 1; $l <= $p; $l++)
			{
				$v = $best[$i][$l - 1] + $sum[$i][$p] - $sum[$i][$l - 1];
				if ($v > $value)
				{
					$value = $v;
					$pick = $l;
				}
			}
			$row[$p] = $value;
			$choice[$i][$p] = $pick;
		}
		$best[] = $row;
	}

	// Back from the last article, finding each one's block
	$kept = array();
	$p = $n;
	for ($i = count($order) - 1; $i >= 0; $i--)
	{
		// Skip plates this article's best doesn't use
		while ($p > 0 && $best[$i + 1][$p] == $best[$i + 1][$p - 1])
		{
			$p--;
		}
		if ($p > 0 && $best[$i + 1][$p] != $best[$i][$p] && $choice[$i][$p] !== null)
		{
			$partid = $order[$i];
			$l = $choice[$i][$p];
			for ($id = $l; $id <= $p; $id++)
			{
				if ($sum[$i][$id] > $sum[$i][$id - 1])
				{
					$kept[$partid][$id] = true;
				}
			}
			$p = $l - 1;
		}
	}

	// Articles that start on the same page (BHL sometimes has an article twice) share
	// their plates
	foreach ($order as $a)
	{
		foreach ($order as $b)
		{
			if ($a != $b && isset($kept[$b]) && $span[$a][0] == $span[$b][0])
			{
				foreach ($kept[$b] as $id => $yes)
				{
					if (isset($links[$a][$id]))
					{
						$kept[$a][$id] = true;
					}
				}
			}
		}
	}
	return $kept;
}

//----------------------------------------------------------------------------------------
// An item's plates and the articles they belong to, or null if we don't have the item
function item_plates($itemid)
{
	global $config;

	$pdo = $config['bhlpdo'];
	if (!$pdo)
	{
		throw new Exception('No bhl.db');
	}

	// The item's pages, each with its types (a page has a row per type) and articles
	$stmt = $pdo->prepare('SELECT PageID, SequenceOrder, PagePrefix, PageNumber, group_concat(PageTypeName, "|") AS types
		FROM page WHERE ItemID = ? GROUP BY PageID ORDER BY SequenceOrder');
	$stmt->execute(array((int)$itemid));
	$rows = $stmt->fetchAll(PDO::FETCH_OBJ);

	if (count($rows) == 0)
	{
		return null;
	}

	$stmt = $pdo->prepare('SELECT PageID, PartID FROM partpage WHERE ItemID = ?');
	$stmt->execute(array((int)$itemid));
	$page_parts = array();
	foreach ($stmt->fetchAll(PDO::FETCH_OBJ) as $r)
	{
		$page_parts[$r->PageID][] = (int)$r->PartID;
	}

	// The item's articles, with their BioStor ids and page counts
	$stmt = $pdo->prepare('SELECT p.PartID, p.Title, p.PageRange,
			(SELECT IdentifierValue FROM partidentifier i WHERE i.PartID = p.PartID AND i.IdentifierName = "BioStor" LIMIT 1) AS biostor,
			(SELECT count(*) FROM partpage x WHERE x.PartID = p.PartID) AS pages
		FROM part p WHERE p.PartID IN (SELECT PartID FROM partpage WHERE ItemID = ?)');
	$stmt->execute(array((int)$itemid));
	$parts = array();
	foreach ($stmt->fetchAll(PDO::FETCH_OBJ) as $r)
	{
		$parts[(int)$r->PartID] = array(
			'PartID'    => (int)$r->PartID,
			'BioStor'   => $r->biostor !== null ? (int)$r->biostor : null,
			'title'     => $r->Title,
			'pageRange' => $r->PageRange,
			'pageCount' => (int)$r->pages,
			'plates'    => array(),
			'possiblePlates' => array(),
		);
	}

	// Where each article's pages are, by sequence
	$span = array();
	foreach ($rows as $r)
	{
		if (isset($page_parts[$r->PageID]))
		{
			foreach ($page_parts[$r->PageID] as $partid)
			{
				$seq = (int)$r->SequenceOrder;
				$span[$partid] = isset($span[$partid])
					? array(min($span[$partid][0], $seq), max($span[$partid][1], $seq)) : array($seq, $seq);
			}
		}
	}

	// Plates. A plate is its labelled pages in a row (a plate can have more than one page,
	// such as a foldout's halves, with blanks between). Modern volumes number each
	// article's plates from 1, so a number can be more than one plate.
	$plates = array();       // id => plate
	$by_number = array();    // number => plate ids
	$unlabelled = array();
	$explanations = array();
	$plate_of = array();     // PageID => plate id
	$families = array();
	$last = null;            // the plate being added to, and its last page's sequence
	foreach ($rows as $r)
	{
		$types = explode('|', $r->types);
		$seq = (int)$r->SequenceOrder;
		$page = array('PageID' => (int)$r->PageID, 'sequence' => $seq);
		$prefix = trim(trim($r->PagePrefix), '.');

		if (preg_match('/^(' . PLATE_WORDS . ')$/i', $prefix) && ($n = plate_number($r->PageNumber)))
		{
			$number = $n[0];
			if ($last && $plates[$last[0]]['number'] == $number && $seq - $last[1] <= 2)
			{
				$id = $last[0];
			}
			else
			{
				$id = count($plates) + 1;
				$plates[$id] = array('id' => $id, 'number' => $number, 'label' => trim($r->PagePrefix . ' ' . $r->PageNumber),
					'style' => $n[1], 'pages' => array());
				$by_number[$number][] = $id;
				$families[] = plate_family($prefix);
			}
			$plates[$id]['pages'][] = $page;
			$plate_of[$r->PageID] = $id;
			$last = array($id, $seq);
		}
		elseif (array_intersect($types, array('Illustration', 'Foldout', 'Map', 'Chart')) && trim($r->PageNumber) == '')
		{
			$unlabelled[] = $page + array('types' => $types, 'parts' => isset($page_parts[$r->PageID]) ? $page_parts[$r->PageID] : array());
		}

		if (in_array('List of Illustrations', $types))
		{
			$explanations[] = $page;
		}
	}

	// How the item numbers and labels its plates (most of them)
	$count = function ($values) {
		$values = array_count_values($values);
		arsort($values);
		return count($values) > 0 ? key($values) : null;
	};
	$item_style  = $count(array_map(function ($p) { return $p['style']; }, $plates));
	$item_family = $count($families);

	// The plate with a number that a mention on page $seq, in article $partid (or none),
	// means: the one in the article's pages, else the nearest. If the item numbers each
	// article's plates from 1, a plate can only be an article's if no other article is
	// between them, so an article's own plates that BHL hasn't labelled don't take
	// another's; then it may be none (null).
	$repeated = count($by_number) < count($plates);
	$between = function ($partid, $first) use ($span) {
		list($from, $to) = $span[$partid];
		$lo = min($first, $from);
		$hi = max($first, $to);
		foreach ($span as $other => $s)
		{
			if ($other != $partid && $s[0] > $lo && $s[1] < $hi && ($s[1] < $from || $s[0] > $to))
			{
				return true;
			}
		}
		return false;
	};
	$choose = function ($number, $seq, $partid) use ($by_number, $plates, $span, $repeated, $between) {
		$best = null;
		$best_distance = PHP_INT_MAX;
		foreach ($by_number[$number] as $id)
		{
			$first = $plates[$id]['pages'][0]['sequence'];
			if ($partid && isset($span[$partid]) && $first >= $span[$partid][0] && $first <= $span[$partid][1])
			{
				return $id;
			}
			if ($repeated && $partid && isset($span[$partid]) && $between($partid, $first))
			{
				continue;
			}
			$distance = abs($first - $seq);
			if ($distance < $best_distance)
			{
				$best = $id;
				$best_distance = $distance;
			}
		}
		return $best;
	};

	// Mentions, on every page that isn't a plate
	$pageids = array_map(function ($r) { return (int)$r->PageID; }, $rows);
	$text = pages_text($pageids);

	$links = array();       // PartID => plate id => mentions
	$unassigned = array();
	$unresolved = array();
	foreach ($rows as $r)
	{
		if (isset($plate_of[$r->PageID]) || !isset($text[$r->PageID]))
		{
			continue;
		}
		foreach (plate_mentions($text[$r->PageID]) as $found)
		{
			if (!isset($by_number[$found['number']]))
			{
				continue;
			}
			if (!plate_word_is_full($found['word']) && plate_family($found['word']) != $item_family)
			{
				continue;
			}
			$mention = array(
				'PageID'       => (int)$r->PageID,
				'sequence'     => (int)$r->SequenceOrder,
				'pageNumber'   => $r->PageNumber,
				'text'         => $found['text'],
				'styleMatches' => $found['style'] == $item_style,
				'citation'     => $found['citation'],
			);
			$sure = $mention['styleMatches'] && !$mention['citation'];

			if (isset($page_parts[$r->PageID]))
			{
				foreach ($page_parts[$r->PageID] as $partid)
				{
					$id = $choose($found['number'], (int)$r->SequenceOrder, $partid);
					if ($id === null)
					{
						$unresolved[] = $mention + array('PartID' => $partid, 'number' => $found['number']);
						continue;
					}
					$links[$partid][$id][] = $mention;
				}
			}
			else
			{
				$id = $choose($found['number'], (int)$r->SequenceOrder, null);
				$unassigned[] = $mention + array('plate' => $id, 'label' => $plates[$id]['label']);
			}
		}
	}

	// Plates run in article order: in a volume, the first article's plates come first,
	// then the next article's, and an article's plates are in a block. Mentions that break
	// this are mostly citations of plates in other works ("Gay, Fauna Chilena, Pl. III")
	// or cross-references to another article's plates. So each article keeps one block of
	// its plates, the blocks in the order of the articles, chosen to keep the most sure
	// mentions; a plate in a block that the article doesn't mention costs GAP mentions,
	// so a block isn't stretched to take in a stray plate. Links left out are returned as
	// outOfSequence, to check.
	// Not every volume is in this order (in item 55127 Pl. VII is an article's near the
	// end), so it is only used if it keeps most (IN_ORDER) of the sure mentions.
	$kept = plates_in_sequence($links, $span, count($plates));
	$sure_count = function ($mentions) {
		return count(array_filter($mentions, function ($m) { return $m['styleMatches'] && !$m['citation']; }));
	};
	$total = 0;
	$in_order = 0;
	foreach ($links as $partid => $by_plate)
	{
		foreach ($by_plate as $id => $mentions)
		{
			$n = $sure_count($mentions);
			$total += $n;
			$in_order += isset($kept[$partid][$id]) ? $n : 0;
		}
	}
	$article_order = $total > 0 && $in_order >= IN_ORDER * $total;
	if (!$article_order)
	{
		$kept = array();
		foreach ($links as $partid => $by_plate)
		{
			foreach ($by_plate as $id => $mentions)
			{
				if ($sure_count($mentions) > 0)
				{
					$kept[$partid][$id] = true;
				}
			}
		}
	}
	$mentioned = array();
	foreach ($kept as $partid => $ids)
	{
		$mentioned += $ids;
	}
	$out_of_sequence = array();

	// Each article's plates. A link is sure if a mention numbers the plate as the item
	// does (roman or arabic) and isn't a citation; mentions numbered the other way are
	// mostly of plates in other works ("De Geer, Mém. iii. 254, pl. 14"), sometimes OCR
	// errors ("Pl. 1." for "Pl. I."), so a link with only those, or only citations, is a
	// possible link, to check. Sure links are numbered after the article's pages, in
	// order of plate number, as BioStor wants.
	foreach ($links as $partid => $by_plate)
	{
		if (!isset($parts[$partid]))
		{
			continue;
		}
		uksort($by_plate, function ($a, $b) use ($plates) {
			return $plates[$a]['number'] - $plates[$b]['number'] ?: $a - $b;
		});
		$order = $parts[$partid]['pageCount'];
		foreach ($by_plate as $id => $mentions)
		{
			$sure = false;
			foreach ($mentions as $mention)
			{
				$sure = $sure || ($mention['styleMatches'] && !$mention['citation']);
			}
			if ($sure && !isset($kept[$partid][$id]))
			{
				$owner = null;
				foreach ($kept as $other => $ids)
				{
					if (isset($ids[$id]) && isset($parts[$other]))
					{
						$owner = $parts[$other]['BioStor'] !== null ? $parts[$other]['BioStor'] : 'PartID ' . $other;
					}
				}
				$out_of_sequence[] = array(
					'BioStor'  => $parts[$partid]['BioStor'],
					'PartID'   => $partid,
					'title'    => $parts[$partid]['title'],
					'plate'    => $plates[$id]['label'],
					'PageIDs'  => array_map(function ($p) { return $p['PageID']; }, $plates[$id]['pages']),
					'why'      => $owner !== null
						? 'out of order with the other articles\' plates; article ' . $owner . ' has this plate'
						: 'out of order with this article\'s other plates, or with the other articles\' plates',
					'mentions' => array_map(function ($m) {
						return array('PageID' => $m['PageID'], 'page' => $m['pageNumber'], 'text' => $m['text']);
					}, $mentions),
				);
				continue;
			}

			$pages = array();
			foreach ($plates[$id]['pages'] as $page)
			{
				// A plate page already in the article keeps its place
				if (isset($page_parts[$page['PageID']]) && in_array($partid, $page_parts[$page['PageID']]))
				{
					continue;
				}
				$pages[] = $sure ? $page + array('order' => $order++) : $page;
			}
			$parts[$partid][$sure ? 'plates' : 'possiblePlates'][] = array(
				'plate'     => $id,
				'number'    => $plates[$id]['number'],
				'label'     => $plates[$id]['label'],
				'pages'     => $pages,
				'inArticle' => count($pages) == 0,
				'mentions'  => $mentions,
			);
		}
	}

	$orphans = array();
	foreach ($plates as $id => $plate)
	{
		if (!isset($mentioned[$id]))
		{
			$orphans[] = $id;
		}
	}

	foreach ($explanations as &$page)
	{
		$page['text'] = isset($text[$page['PageID']]) ? $text[$page['PageID']] : '';
	}
	unset($page);

	// What to do: for each article, the plates to add and where. The article's pages
	// are 0 to n-1 (n = pageCount), so its first missing plate goes at n, the next at
	// n+1, and so on, in order of plate number.
	$evidence = function ($mentions) {
		$sure = array_values(array_filter($mentions, function ($m) { return $m['styleMatches'] && !$m['citation']; }));
		return array_map(function ($m) {
			return array('PageID' => $m['PageID'], 'page' => $m['pageNumber'], 'text' => $m['text']);
		}, array_slice($sure, 0, 3));
	};
	$articles = array();
	$possible = array();
	foreach ($parts as $part)
	{
		$add = array();
		$attached = array();
		foreach ($part['plates'] as $plate)
		{
			if ($plate['inArticle'])
			{
				$attached[] = $plate['label'];
				continue;
			}
			$sure = count(array_filter($plate['mentions'], function ($m) { return $m['styleMatches'] && !$m['citation']; }));
			foreach ($plate['pages'] as $page)
			{
				$add[] = array(
					'position' => $page['order'],
					'PageID'   => $page['PageID'],
					'plate'    => $plate['label'],
					'mentions' => $sure,
					'evidence' => $evidence($plate['mentions']),
				);
			}
		}
		if (count($add) > 0)
		{
			$articles[] = array(
				'BioStor'   => $part['BioStor'],
				'PartID'    => $part['PartID'],
				'title'     => $part['title'],
				'pageRange' => $part['pageRange'],
				'pageCount' => $part['pageCount'],
				'addPlates' => $add,
				'alreadyAttached' => $attached,
			);
		}
		foreach ($part['possiblePlates'] as $plate)
		{
			$possible[] = array(
				'BioStor'  => $part['BioStor'],
				'PartID'   => $part['PartID'],
				'title'    => $part['title'],
				'plate'    => $plate['label'],
				'PageIDs'  => array_map(function ($p) { return $p['PageID']; }, $plate['pages']),
				'why'      => 'only mentions numbered unlike the item\'s plates, or that look like citations',
				'mentions' => array_map(function ($m) {
					return array('PageID' => $m['PageID'], 'page' => $m['pageNumber'], 'text' => $m['text']);
				}, $plate['mentions']),
			);
		}
	}

	$plate_summary = function ($id) use ($plates) {
		return array('plate' => $plates[$id]['label'],
			'PageIDs' => array_map(function ($p) { return $p['PageID']; }, $plates[$id]['pages']));
	};

	return array(
		'ItemID'   => (int)$itemid,
		'articles' => $articles,
		'toCheck'  => array(
			'possiblePlates' => $possible,
			'outOfSequence'  => $out_of_sequence,
			'orphanPlates'   => array_map($plate_summary, $orphans),
			'mentionsOutsideArticles' => array_map(function ($m) {
				return array('plate' => $m['label'], 'PageID' => $m['PageID'], 'page' => $m['pageNumber'], 'text' => $m['text']);
			}, $unassigned),
			'unresolvedMentions' => array_map(function ($m) {
				return array('PartID' => $m['PartID'], 'number' => $m['number'], 'PageID' => $m['PageID'], 'page' => $m['pageNumber'], 'text' => $m['text']);
			}, $unresolved),
			'unlabelledIllustrations' => $unlabelled,
			'explanations' => $explanations,
		),
		'plateNumbering' => array(
			'style'    => $item_style,
			'word'     => $item_family,
			'restartsInEachArticle' => count($by_number) < count($plates),
			'inArticleOrder' => $article_order,
			'sureMentionsInOrder' => $in_order . ' of ' . $total,
		),
		'plates' => array_values($plates),
	);
}
