# BHL Elastic

This repo explores a version of the Biodiversity Heritage Library (BHL) that uses Elasticsearch as both datastore and search engine. Initially BHL Elastic is limited to the subset of BHL that I used for [BHL Light](https://iphylo.org/bhl-light/), which is an experimental interface to BHL based on CouchDB that I released in 2025. BHL Light has a little over 2 million scanned pages from BHL.

The rationale for using Elasticsearch is that one of the most important things a digital library must offer the user is the ability to find things, something Elasticsearch excels at.

The use of Elasticsearch doesn’t rule out other approaches, for example I am also exploring RDF, which treats BHL as a graph rather than a collection of searchable text and images. There is a lot of overlap between these projects, for example my goal is for every page in BHL Elastic to be rendered as both HTML and JSON-LD, so implicitly everything is RDF.

## File arrangement

- `bhl-ocr-store` Word coordinates for the pages in the BHL-Light set of items, made by `export.php` in [bhl-ocr-store](https://github.com/rdmpage/bhl-ocr-store)
- `bhlcol` Local version of the Catalogue of Life taxonomy database
- `bhldata` Copy of the BHL data files from AWS
- `bhlocr` Dataset of OCR text for all BHL items in `bhldata`

## Data sources

### Metadata

The starting point for BHL Elastic is the data and images made available by BHL on [AWS](https://registry.opendata.aws/bhl-open-data/). The metadata for titles, items, parts, and pages is extracted from the TSV files in the `data` folder of the AWS data dump. The BHL data dumps are downloaded and stored in the `bhldata` folder. The file `last-updated.txt` in that folder gives you the version of data used to populate the Elasticsearch index.

### Images and OCR text

Images and OCR text are retrieved from the `images` and `ocr` folders in the AWS data dump, respectively. The OCR text is plain text with no word or line coordinates.

### Page layout

The [bhl-ocr-store](https://github.com/rdmpage/bhl-ocr-store) generates a local copy of the OCR, with word coordinates, for all items in the Biodiversity Heritage Library. This generates large files which are typically stored on an external hard drive. A subset of word coordinates for the items in BHL Elastic is in the local `bhl-ocr-store` folder. The availability of word cordinates enables us to display text on top of scanned images, and also to place text annotations correctly.


## Indexing using Elasticsearch

The first step is to create an Elasticsearch database of information about individual pages. Each page is stored as a JSON document with information about the **item** the page belongs to (a BHL item usually corresponds to a volume in a physical library that has been scanned and put online), the **title(s)** that item, belongs to, and any **parts** the page belongs to. A BHL part is typically either an article or a book chapter, that is, a recognisable chunk of an **item**.

The page document includes a URL for the thumbnail image of the scanned page (on AWS), and the OCR text so that Elasticsearch can index it. It also includes the order in which the page appears in the scanned item (this enables us to order the pages if we want to display an item, as well as construct URLs for images).

We also create Elasticsearch documents for BHL titles, items, and parts. This enables us to do “catalogue” style searches (find articles by title) in addition to full text search.

At this point we have the core of BHL Elastic. In addition to listing search results by page, we can also group pages by clusters of pages, such as BHL item or part. This enables us to simplify search results. For example if five pages in the search results are from the same part, we can display the part as one of the search results, with the individual pages listed as being members of that part. This enables us to avoid one limitation of the current BHL search experience which treats OCR text for the whole item as a single block of text. This can lead to cases where pages that have the exact text being searched for are not the top hits in the search results.

## Displaying BHL content

As mentioned above, one goal of BHL Elastic is that each web page has a corresponding JSON-LD document. Hence views such as the items in a title are firstly rendered as an [ItemList](https://schema.org/ItemList), and the ItemList is then rendered as HTML. The web page is essentially a simple rendering of the JSON-LD document. This means that an API interface becomes trivial (we just return the JSON-LD document), and the HTML for the web page can embed the JSON-LD for better findability by search engines. It also means that we keep the BHL Elastic project aligned with any RDF version of BHL (because we aim to generate the same RDF whether from Elasticsearch or a triplestore).

### Displaying an item or part

Central to any interface to BHL is the actual content, the scanned pages. Given that we have already adopted JSON-LD, and that the conmtent we want to display is an ordered list of pages, the obvious approach is to model the item or part we want to display using the International Image Interoperability Framework, [IIIF](https://iiif.io). Initially I was reluctant to adopt IIIF because most IIIF viewers do not make good document viewers, they are very much focussed on interacting with a single image rather than scrolling back and forth through pages.  Hence as a reader the IIIF experience, well sucks. 

However, once you start to model a multipage document, it becomes obvious that all hard the work has already been done by IIIF. Hence the approach I’ve adopted is to model an item or part using the IIIF [Presentation API 3.0](https://iiif.io/api/presentation/3.0/), but to have my own custom IIIF viewer. At the same time, to ensure that my interpretation of IIIF is correct (or, at least, reasonable) I also use [TIFY](https://tify.rocks) to validate the IIIF. In using TIFY I ended up forking codebase to fix a few subtle bugs I encountered while displaying IIIF.

To summarise, for any item or part we generate a IIIF manifest that describes the document. This manifest is in JSON-LD format, and hence maintains the pattern of output being available in both machine readable and web formats.

### Everything is an annotation

In IIIF, the manifest representing a document is a series of one or more abstract “canvases” onto which is “painted” content, such as images. Hence for a BHL item each page has a canvas, which we arbitrarily set to be the same size as the pixel dimensions the scanned image for that page. **Any** content we add to that canvas is an annotation. For example, the image of the scanned page is an annotation. We can have annotations that cover the whole canvas, or refer to just part of it (for example, the region that corresponds to a block of text, a figure, or a word).

The convention I’ve adopted here is to store the scanned page image URL directly in the IIIF manifest, but any other annotations are accessible via web services listed in the **annotations** field of the manifest. For example, for BHL PageID 48772037 there are two annotation webservices listed, one returns OCR text, and one returns annotations.

```
      "annotations": [
        {
          "id": "http://localhost/bhl-elastic/iiif.php?page=48772037",
          "type": "AnnotationPage"
        },
        {
          "id": "http://localhost/bhl-elastic/iiif.php?page=48772037&annotations=names",
          "type": "AnnotationPage"
        }
      ]
```

#### Displaying parts in an item

If an item contains parts (i.e., articles), then those parts are included in the IIIF manifest as “structures” of type “Range”. Each range lists the pages in the corresponding part. In a IIIF viewer these are typically displayed as a table of contents for the item being viewed.

#### Displaying page images

At a minimum the IIIF manifest contains the URL of the large version of scanned image on AWS for each page. Note that we don’t support the [IIIF image API](https://iiif.io/api/image/3.0/), we simply provide the largest available image scan. This avoids the need to support the image API and still have a zoomable image. However, if we want to support more sophisticated uses of IIIF, such as [Allmaps](https://allmaps.org), we will need to support the image API.

#### Displaying text

OCR text for a page can be included in several ways. The simplest is as a single block of text, e.g. `iiif.php?page=48772037&text=page`. This requires no information beyond what the Elasticsearch index stores. IIIF viewers such as TIFY will happily display the text.

Here is an example of page-level text:

```
{
    "@context": [
        "http://iiif.io/api/extension/text-granularity/context.json",
        "http://iiif.io/api/presentation/3/context.json"
    ],
    "id": "http://localhost/bhl-elastic/iiif.php?page=48772037&text=page",
    "type": "AnnotationPage",
    "items": [
        {
            "id": "http://localhost/bhl-elastic/iiif/canvas/48772037/page/1",
            "type": "Annotation",
            "motivation": "supplementing",
            "textGranularity": "page",
            "body": {
                "type": "TextualBody",
                "value": "NEW DESCRIPTIONS\nbristles on ventral portion. Tarsomere II deli-\ncate, thin, smooth, covered thickly with paired\nbristles on ventral portion. A pair of claws\nstrong. Pectines : A pair of pectines well deve-\nloped and more than four times as long as\nwide, middle lamillae divided into 8-9 small\npieces. Fulcra distinct. Lamillae and fulcra\ncovered with setae. Pectinal teeth strong in\nmale and 17/17 in number and 18/18 in fe-\nmale. Basal piece smooth, not much sclerotized\nFigs. 1-5. Lychas ( Alterotrichus ) kharpadi sp. nov.\n1. Dorsal aspects of carapace; 2. Dorsal view of\nmovable finger of pedipalp; 3. Ventral aspects of\ncephalothoracic sternum, genital operculum and pec-\ntines; 4. Dorsal aspects of tergite III; 5. Lateral\naspects of Metasomal segment V & Telson.\nand invaginated on anterior margin as in fig.\n3. Genital operculum wider than long, a pair\nof sclerites exposed posteriorly in male through\nwhich male papillae visible, while completely\nfused in female. Cephalothoracic sternum\ntriangular.\nMesosoma : All tergites sparsely granular.\nTergites I- VI monocarinated, with three dark\nand four yellow spots on posterior portion -as\nin fig. 4. Lateral margins crenulated, posterior\nsmooth. Pretergal portion finely granular.\nTergite VII more granular and with four\ncrenulated carinae. Lateral and posterior\nmargins granular. Sternites III-VI smooth,\nlateral and posterior-margins also smooth, each\nsternite with a pair of book lungs. Last sternite\n635",
                "format": "text/plain"
            },
            "target": "http://localhost/bhl-elastic/iiif/canvas/48772037"
        }
    ]
}
```

Note the `textGranularity` field. This uses terms from the IIIF [Text Granularity Extension](https://iiif.io/api/extension/text-granularity/), in the example above, `page`. Other levels of granularity are supported, such as line and word. Doing this requires us to know where on the page the text appears.



##### Locating text on the page

A block of text is fine for indexing, but how do we align the OCR text with the text that appears in the scanned page? The tools used to generate the OCR text typically also store coordinate information at various levels of granularity, such as  paragraph, line, or word.

[describe how we add coordinates to annotations]


#### Displaying other annotations

Annotations in the narrower sense of highlighting taxonomic names or geographic coordinates.



### Beyond text

#### Geospatial indexing

When we load pages into Elastic we uses a series of regular expressions to locate latitude and longitude pairs. These are added to the Elasticsearch document for the corresponding page in the following format:

This means we can search BHL content geospatially, for example by finding references within a bounding box. We make use of this in the web interface to BHL Elastic where the list of references displayed changes as the user pans and zooms around the map.

#### Taxonomic indexing

One of the best know features of BHL is the taxonomic indexing of pages, whereby GlobalNames provides a list of all taxonomic names in BHL and the pages that those names appear on. In BHL Elastic I use a different approach, using taxonomic f8nder, with is a PHP port of Patrick O’Leary’s taxi finder. The advatnnathe of a bespoke name finder is that it is easy t9 explore how tweaking the code can improve name find8ng.

The taxonomic indexing distinguishes between two kinds of name occurrence, simple name strings, and those with qualifiers such as “sp. nov.”. The later indicate that this is the firs5 time a name has been published.


#### Reference matching

One common tsk with bibliographic data is to match reference strings, for example, given this reference from a paper or taxonomic database, do we have that reference in BHL Elastic. To support this we provide a reconciliation API. There is a web interface to this API at match.php. 


=== claude ===

I think the draft works well. It explains the reasoning as well as the mechanics: why Elasticsearch, why IIIF despite your doubts, and why every page is also JSON-LD. The "everything is an annotation" section explains IIIF more clearly than most introductions do. Below is what I'd suggest, starting with where the draft and the code disagree.

Where the text doesn't match the code
1. Taxonomic indexing says Global Names supplies the names. That's true of BHL itself, but this repo finds names with taxonfinder-php (tagging.php) and then matches them to the Catalogue of Life in bhlcol/ (--classify). If you mean to describe BHL's approach for contrast, I'd say so and then describe your own.
2. Images. The draft says the manifest gives "the full size scanned image". The code actually points to _large.webp (and _thumb.webp for thumbnails) under the bhl_images setting. These are web derivatives, not the original scans, so I'd say that.
3. Text levels. Only text=page is described, but the default is text=line, and there's also text=word (which your own viewer uses) and text=none. A short list of the four would help, with a note that TIFY works best with lines.
4. Annotation endpoints. The example says one service "returns annotations". It would be clearer to say it returns scientific names, and to mention the matching annotations=geo endpoint.
5. Indexing. The draft describes only page documents, but load-metadata.php also creates documents for titles, items and parts.

Gaps to fill
- "[describe how we add coordinates…]": the story is already in the code. The word boxes come from the Internet Archive OCR (bhl-ocr-store), but the searchable text is BHL's own OCR. The two don't always agree, because pages may have been OCRed again or by an LLM. So align.php lines the two word lists up, allowing for missing or misread words, and then looks up where each search hit or annotation sits on the page image. This step is worth explaining because it isn't obvious.
- "Displaying other annotations" and "Geospatial indexing" are stubs. tagging.php already has a good description of the stored fields (locations, names, new_names, annotations, including sp. nov. detection) that you could adapt.
- Things not mentioned yet:
  - classifying pages by the Catalogue of Life and browsing by taxon
  - search inside an item (IIIF Content Search, iiif-search.php)
  - the reconciliation service (reconcile.php)
  - the name cards
  - the TIFY links we just added
- "How it works" order: a short list of the steps for building the index from scratch would help: load-metadata.php → load-ocr.php → load-annotations.php → web pages (index.php, api.php, iiif.php).
- File arrangement lists only the data folders. It could add tify/, testsets/, the viewer files and the main scripts. Also, bhlocr/ looks empty here. If it lives on the external drive, say so, as you do for the full OCR store.

Small fixes
- Typos: "implicity", "lareg", "cordinates", "conmtent", "all hard the work" (→ "all the hard work"), "forking codebase" (→ "forking the codebase"), "the title(s) that item, belongs to", "the pixel dimensions the scanned image", "best know", "we uses".
- Naming: "BHL Light" and "BHL-Light" are both used, and "Elastic" sometimes stands for Elasticsearch. Picking one form of each would help.
- Example URLs use localhost/bhl-elastic, but the local server is on port 4000. That's fine as an illustration, but a reader might try to open them.
- "well sucks" is fine if you want the informal tone. It's the only place the register drops that far.

I haven't changed anything. I can make any of these edits whenever you're ready.





