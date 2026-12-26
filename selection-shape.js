// One outline around several boxes, for showing selected text (see viewer.js).
//
// SelectionShape.outline([[left, top, right, bottom], ...], radius) gives the path (the
// "d" of an SVG path, for fill-rule evenodd) around everything the boxes cover, with
// rounded corners. Boxes that touch or overlap become one shape; others are separate.
//
// Adapted from buildHighlightSilhouette() in textglide 0.1.1,
// https://github.com/exezbcz/textglide, which has this licence:
//
// MIT License
//
// Copyright (c) 2026 Ondřej Pulc
//
// Permission is hereby granted, free of charge, to any person obtaining a copy
// of this software and associated documentation files (the "Software"), to deal
// in the Software without restriction, including without limitation the rights
// to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
// copies of the Software, and to permit persons to whom the Software is
// furnished to do so, subject to the following conditions:
//
// The above copyright notice and this permission notice shall be included in all
// copies or substantial portions of the Software.
//
// THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
// IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
// FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
// AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
// LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
// OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
// SOFTWARE.

(function () {

	// Join intervals [from, to] that touch or overlap
	function merge(intervals) {
		var merged = [];
		intervals.sort(function (a, b) { return a[0] - b[0]; }).forEach(function (interval) {
			var last = merged[merged.length - 1];
			if (last && interval[0] <= last[1]) {
				last[1] = Math.max(last[1], interval[1]);
			} else {
				merged.push(interval.slice());
			}
		});
		return merged;
	}

	// The parts of intervals a that are not in intervals b (both merged)
	function subtract(a, b) {
		var result = [];
		var from = 0;
		a.forEach(function (interval) {
			var start = interval[0];
			while (from < b.length && b[from][1] <= start) {
				from++;
			}
			for (var i = from; i < b.length && b[i][0] < interval[1]; i++) {
				if (b[i][0] > start) {
					result.push([start, b[i][0]]);
				}
				start = b[i][1];
			}
			if (start < interval[1]) {
				result.push([start, interval[1]]);
			}
		});
		return result;
	}

	// The edges, [x1, y1, x2, y2], around what the boxes cover, clockwise (on a screen)
	function find_edges(boxes) {
		var ys = [];
		boxes.forEach(function (box) {
			ys.push(box[1], box[3]);
		});
		ys = ys.sort(function (a, b) { return a - b; }).filter(function (y, i) {
			return i === 0 || y !== ys[i - 1];
		});

		// Going down the page, the boxes that the row reached is in
		var waiting = boxes.slice().sort(function (a, b) { return a[1] - b[1]; });
		var next_box = 0;
		var active = [];

		// Where each side (left or right, by its x) that is still going down started
		var lefts = new Map();
		var rights = new Map();
		function sides(open, xs, y, add) {
			open.forEach(function (start, x) {
				if (!xs.has(x)) {
					add(x, start, y);
					open.delete(x);
				}
			});
			xs.forEach(function (x) {
				if (!open.has(x)) {
					open.set(x, y);
				}
			});
		}

		var edges = [];
		var above = [];
		ys.forEach(function (y, i) {
			var next = ys[i + 1];
			while (next_box < waiting.length && waiting[next_box][1] <= y) {
				active.push(waiting[next_box++]);
			}
			active = active.filter(function (box) {
				return box[3] > y;
			});
			var here = next === undefined ? [] : merge(active.map(function (box) {
				return [box[0], box[2]];
			}));
			subtract(here, above).forEach(function (part) {
				edges.push([part[0], y, part[1], y]);
			});
			subtract(above, here).forEach(function (part) {
				edges.push([part[1], y, part[0], y]);
			});
			sides(lefts, new Set(here.map(function (part) { return part[0]; })), y, function (x, start, end) {
				edges.push([x, end, x, start]);
			});
			sides(rights, new Set(here.map(function (part) { return part[1]; })), y, function (x, start, end) {
				edges.push([x, start, x, end]);
			});
			above = here;
		});
		return edges;
	}

	// Join edges end to end into closed contours, each a list of points
	function find_contours(edges) {
		var from = {};
		edges.forEach(function (edge) {
			var key = edge[0] + ',' + edge[1];
			(from[key] = from[key] || []).push(edge);
		});
		// How far right edge b turns from edge a; where shapes meet at a corner, turning
		// right keeps them separate
		function turn(a, b) {
			var ax = a[2] - a[0], ay = a[3] - a[1];
			var bx = b[2] - b[0], by = b[3] - b[1];
			return Math.atan2(ax * by - ay * bx, ax * bx + ay * by);
		}
		var used = new Set();
		var contours = [];
		edges.forEach(function (first) {
			var points = [];
			var edge = first;
			while (edge && !used.has(edge)) {
				used.add(edge);
				points.push([edge[0], edge[1]]);
				var best = null;
				(from[edge[2] + ',' + edge[3]] || []).forEach(function (next) {
					if (!used.has(next) && (!best || turn(edge, next) > turn(edge, best))) {
						best = next;
					}
				});
				edge = best;
			}
			// Only the corners
			points = points.filter(function (p, i) {
				var a = points[(i + points.length - 1) % points.length];
				var b = points[(i + 1) % points.length];
				return (p[0] - a[0]) * (b[1] - p[1]) !== (p[1] - a[1]) * (b[0] - p[0]);
			});
			if (points.length >= 4) {
				contours.push(points);
			}
		});
		return contours;
	}

	function format(x, y) {
		return Math.round(x * 100) / 100 + ' ' + Math.round(y * 100) / 100;
	}

	// The path around one contour. Inner corners are rounded half as much as outer ones,
	// as they are next to words that are not selected.
	function round_contour(points, radius) {
		return points.map(function (p, i) {
			var a = points[(i + points.length - 1) % points.length];
			var b = points[(i + 1) % points.length];
			var before = Math.hypot(p[0] - a[0], p[1] - a[1]);
			var after = Math.hypot(b[0] - p[0], b[1] - p[1]);
			var outer = (p[0] - a[0]) * (b[1] - p[1]) - (p[1] - a[1]) * (b[0] - p[0]) > 0;
			var r = Math.min(outer ? radius : radius / 2, before / 2, after / 2);
			return (i === 0 ? 'M' : 'L')
				+ format(p[0] + (a[0] - p[0]) * r / before, p[1] + (a[1] - p[1]) * r / before)
				+ 'Q' + format(p[0], p[1]) + ' '
				+ format(p[0] + (b[0] - p[0]) * r / after, p[1] + (b[1] - p[1]) * r / after);
		}).join('') + 'Z';
	}

	function outline(boxes, radius) {
		boxes = boxes.filter(function (box) {
			return box[2] > box[0] && box[3] > box[1];
		});
		return find_contours(find_edges(boxes)).map(function (points) {
			return round_contour(points, radius);
		}).join('');
	}

	window.SelectionShape = { outline: outline };
})();
