// name-card.js
//
// A card saying what the Catalogue of Life makes of a scientific name printed in BHL,
// opened by clicking a name in the viewer (viewer.js).
// It asks api.php?name= (with the page or article the name is on, so a homonym is
// narrowed to what was resolved there) and shows, for each taxon the name can be:
// whether the name is the accepted name or, say, a synonym of it; its lineage, each
// step a link into the taxon browser; and links to the pages about it, the pages
// naming it by any name, and its CoL page. Last, a search of the text for the name as
// printed, which is what clicking a name did before.
//
//   NameCard.open(name, context, anchor, options)
//     name     the name as printed (taxonfinder's)
//     context  { page: PageID } or { part: PartID }, or null
//     anchor   the element clicked, or a DOMRect, to place the card by
//     options  { terms: ["sp. nov.", ...] } (nomenclatural statements after it)
//
// Needs name-card.css. Links are relative to the site's root (index.php, api.php), where
// both the viewer and the site's pages are.

(function () {
	'use strict';

	var card = null;
	var last_anchor = null;
	var request = 0;

	// Ranks whose names are printed in italics
	var ITALIC = ['genus', 'subgenus', 'section', 'species', 'subspecies', 'variety', 'form', 'infraspecific name'];

	function escape(s) {
		return String(s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}

	function taxon_name(taxon) {
		var html = escape(taxon.name);
		return ITALIC.indexOf(taxon.taxonRank) >= 0 ? '<i>' + html + '</i>' : html;
	}

	function taxa_url(path, mentions) {
		return 'index.php?taxon=' + encodeURIComponent(path) + (mentions ? '&mentions=1' : '');
	}

	// The taxon's lineage from the top, as links, the taxon last
	function lineage_html(taxon) {
		var steps = [];
		for (var t = taxon; t; t = t.parentTaxon) {
			steps.unshift('<a href="' + escape(taxa_url(t.identifier)) + '"'
				+ (t.taxonRank ? ' title="' + escape(t.taxonRank) + '"' : '') + '>' + taxon_name(t) + '</a>');
		}
		return '<p class="name-card-lineage">' + steps.join(' <span aria-hidden="true">›</span> ') + '</p>';
	}

	// One taxon the name can be
	function taxon_html(taxon, printed) {
		var html = '<div class="name-card-taxon">';

		// "Synonym of Atrina pectinata", from "Pinna pectinata is a synonym of Atrina pectinata"
		if (taxon.alternateName) {
			var m = (taxon.description || '').match(/ is an? (.+) of .+$/);
			var status = m ? m[1] : 'another name';
			html += '<p class="name-card-status">' + escape(status.charAt(0).toUpperCase() + status.slice(1))
				+ ' of ' + taxon_name(taxon) + '</p>';
		} else {
			html += '<p class="name-card-status">Accepted name'
				+ (taxon.name.toLowerCase() !== printed.toLowerCase() ? ' (as ' + taxon_name(taxon) + ')' : '')
				+ (taxon.taxonRank ? ', ' + escape(taxon.taxonRank) : '') + '</p>';
		}

		html += lineage_html(taxon);

		html += '<p class="name-card-links">'
			+ '<a href="' + escape(taxa_url(taxon.identifier)) + '">Pages about it</a>'
			+ ' · <a href="' + escape(taxa_url(taxon.identifier, true)) + '">Pages naming it</a>'
			+ ' · <a href="' + escape(taxon.id) + '">Catalogue of Life</a></p>';

		return html + '</div>';
	}

	function make_card() {
		card = document.createElement('div');
		card.className = 'name-card';
		card.setAttribute('role', 'dialog');
		card.setAttribute('aria-label', 'About this name');
		card.hidden = true;
		document.body.appendChild(card);

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && !card.hidden) {
				close();
			}
		});
		document.addEventListener('mousedown', function (event) {
			if (!card.hidden && !card.contains(event.target) && !(last_anchor && last_anchor.contains && last_anchor.contains(event.target))) {
				close();
			}
		});
		card.addEventListener('click', function (event) {
			if (event.target.closest('.name-card-close')) {
				close();
			}
		});
		window.addEventListener('resize', function () {
			if (!card.hidden) {
				place();
			}
		});
	}

	function close() {
		card.hidden = true;
		request++;
		if (last_anchor && last_anchor.focus) {
			last_anchor.focus();
		}
	}

	// Below the name, or above it if there is no room, kept on the screen
	function place() {
		var rect = last_anchor && last_anchor.getBoundingClientRect ? last_anchor.getBoundingClientRect() : last_anchor;
		if (!rect) {
			return;
		}
		var margin = 8;
		var width = card.offsetWidth;
		var height = card.offsetHeight;
		var left = Math.min(Math.max(margin, rect.left), window.innerWidth - width - margin);
		var top = rect.bottom + 6;
		if (top + height > window.innerHeight - margin && rect.top - height - 6 > margin) {
			top = rect.top - height - 6;
		}
		card.style.left = Math.max(margin, left) + 'px';
		card.style.top = Math.max(margin, top) + 'px';
	}

	function render(name, options, body) {
		var terms = options && options.terms && options.terms.length ? ' <span class="name-card-terms">' + escape(options.terms.join(', ')) + '</span>' : '';
		card.innerHTML = '<button type="button" class="name-card-close" aria-label="Close">×</button>'
			+ '<h2 class="name-card-name">' + escape(name) + terms + '</h2>'
			+ body
			+ '<p class="name-card-search"><a href="index.php?q=' + encodeURIComponent(name) + '">Search the text for “' + escape(name) + '”</a></p>';
		place();
	}

	function open(name, context, anchor, options) {
		if (!card) {
			make_card();
		}
		last_anchor = anchor;
		card.hidden = false;
		render(name, options, '<p class="name-card-status">Looking it up…</p>');

		var mine = ++request;
		var params = new URLSearchParams({ name: name });
		if (context && context.page) {
			params.set('page', context.page);
		} else if (context && context.part) {
			params.set('part', context.part);
		}

		fetch('api.php?' + params.toString())
			.then(function (response) {
				return response.status === 404 ? { itemListElement: [] } : response.json();
			})
			.then(function (list) {
				if (mine !== request) {
					return;
				}
				var items = (list.itemListElement || []).map(function (element) { return element.item; });
				var body;
				if (items.length === 0) {
					body = '<p class="name-card-status">Not a name the Catalogue of Life has (it may be misread, or misspelt).</p>';
				} else {
					body = (items.length > 1 ? '<p class="name-card-status">This name has ' + items.length + ' meanings; the page does not settle which.</p>' : '')
						+ items.map(function (taxon) { return taxon_html(taxon, name); }).join('');
				}
				render(name, options, body);
			})
			.catch(function () {
				if (mine === request) {
					render(name, options, '<p class="name-card-status">Could not look the name up.</p>');
				}
			});
	}

	window.NameCard = { open: open, close: close };
})();
