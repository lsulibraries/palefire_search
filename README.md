# Palefire Search

Combined Search (working name "the Index"): the search page at `/v2/search`, in the Palefire theme.

- **Local sources** (Pages, Questions & Answers, Gear, News, Staff,
  E-Textbooks, PDF Finding Aids, Oral histories): direct Search API queries on
  the `bento_search` index, matching all words. PDF Finding Aids searches
  finding aids and Oral histories the oral history abstracts, each an archive
  record type (`record_field`/`record_types` in `SearchSources`). Oral
  histories has a Series list under it listing every series, those with no
  match disabled. Old addresses (`refine[]=archive:oral_history`,
  `archive:series:…`) still work: they're read as the Oral histories source.
  A quoted phrase must appear as typed: the server only matches words, so
  `LocalSearch::withPhrases()` reads the records with all its words (up to
  1,000) for the phrase, and keeps the answer a day or until a reindex.
  Results mark the phrase whole, and an archive record found by it shows the
  words around the phrase in its PDF in place of the processor's excerpt.
- **External sources** (Discovery, Catalog, Journals, Databases, Research
  Guides, Scholarly Repository): each from its own service. Their sections load
  after the page. Research Guides and Databases list in full on this page
  (`lists_here`): a section's closing row filters to that source, and the
  heading's Go to link leads to the guides site.

## Databases

`DatabaseSearch` reads the A-Z Databases list's own search
(`https://guides.lib.lsu.edu/process/az/dbsearch`, site 5512, no key), the
address the list's page fills its results from. It matches each database's
subjects as well as its name and description, so "nutrition" finds the 18
databases under Nutrition & Food Sciences, where the site's Database tiles
found 2: their search tags hold one subject each, if any. The address returns
every match at once whatever its page settings say, so the answer is kept ten
minutes and paged here. It finds nothing for a quoted phrase, so phrases are
sent as their words and the page says so. If it can't be read, the Database
tiles (Tiles in category 66) answer instead (`local_backup`), with a note
that they know fewer subjects. The address is written for that page and could
change.


## Scholarly Repository

The repository's own search lets this server through its firewall, and it
reads each document's full text. `RepositorySearch` asks its JSON address
(`https://repository.lsu.edu/do/search/results/json`, no key), which answers 25
results at a time from a `start`, sorted by relevance or newest
(`sort=date_desc`), with years as `start_date` and `end_date` (month/day/year).
Each answer is kept for ten minutes. It has no abstracts, so each row takes its
abstract and kind from the copy below, matched by address, and gets an Open
online link when the answer has a download.

`RepositoryHarvest` copies every record over the OAI-PMH feed
(`https://repository.lsu.edu/do/oai/`; qualified Dublin Core: title, authors,
abstract, keywords, type, date, series, page address) into the
`palefire_search_repository` table. When the live search can't be read (a 403
means the firewall stopped letting this server through), the copy answers
instead, with a note: all words required, titles weighted, with MySQL full-text
indexes, and no full text. The live search can't sort oldest first, so the
source offers relevance and newest only.

The table comes from `drush updb` (`palefire_search_update_11001`, and
`11002` indexes its addresses). Fill it once
with drush, which takes about half an hour (82,000 records, 100 a page):

```
drush palefire-search:repository-harvest
```

After that, cron reads a few pages a run: what changed, daily, and everything
monthly, dropping records the repository no longer lists (the feed doesn't
report deletions). A run saves its place after each page, so an interrupted one
carries on next time. `--status` says how many records are held, `--full`
starts a full run now, and `--pages=N` stops after N pages.

Changes, 2026-11-12: the Scholarly Repository was a link only after its search
began refusing this server. It's a section again in All and Research, from the
harvested copy, with a Year published filter and date sorting.

Changes, 2026-11-19: the repository lets this server through again, so its own
search answers, full text included, and the copy adds abstracts and stands in
when it fails. Oldest first is gone: the repository's search can't do it.

Journals (in Research) is the homepage's e-journal search: the titles in the
Libraries' online holdings, from Discovery's own service and proxy
(`/edsapi/publication/search`), limited to journals, newspapers, newsletters and
reports. Each row lists up to three packages, best first (running to today,
reaching furthest back, no delay), with their years and any delay, and links to
the service's page for the rest. The service drops its Type counts once a type
is chosen, so the Type filter has no numbers. Paging stops at record 251.

Discovery also asks for the journal a search names (`relatedcontent=emp`, first
page only) and shows it in a card above its rows, with the same coverage lines.
The service offers near matches too, so the card appears only when the title is
the search itself, case, punctuation and a leading "The" aside
(`JournalSearch::sameTitle()`).

Discovery's filters: Limit to (full text, peer reviewed, in the Libraries'
collection, EPUB e-books) are the service's limiters, and each narrows. Type and
Language go in one facet filter, so values of one widen and the two together
narrow. Language uses the facet, not the `LA99` limiter, which reads only some
databases and found 13 French results where the facet counts 65. A language
filter takes every name the facet uses for it (`spanish` and `spanish;
castilian`). Once a language is chosen, the service counts the others within it,
so the languages show no numbers then. The API profile doesn't search the LSU
catalog database, so Discovery's own site shows catalog books this list doesn't:
they're in the Catalog section.

The Catalog uses two public services together. Its results feed chooses and
orders the rows, because only the feed ranks by relevance. Its web service then
adds each row's copies and availability, from `/v2/search/holdings`, which loads
after the rows and is kept for two minutes. Copies link to the shelf map, the
catalog's hold page (its sign-in, then the hold form), or the Special Collections request form. If the feed goes down, the web service
answers the search too, newest first and saying so. It has no working Type or Year
filter, so a search using one shows the failure message instead.

`src/SearchSources.php` holds every source and mode. To swap a service (such as
Discovery to Alma), change its definition and add an adapter in
`src/ExternalSearch.php`. Source keys are in shared addresses, so keep them
stable.

## Citations

Each result that can be cited carries a COinS context object in an empty
`span.Z3988` beside its title, which Zotero's browser button reads. `Citation`
writes them, and each source describes its own records from the data it was
given (`cite()` in `CatalogSearch`, `DiscoverySearch`, `RepositorySearch` and
`LocalSearch`), not from the printed line. Journals, staff, gear, news and
pages have none. Research guides and databases are web pages (`rft.type`
`webpage`, with `pf.kind` `guide` or `database`), so they can go on a list; the
theme leaves them out of Export citations unless they're on one. A database is
cited at the A-Z list's permanent address (`go.php?c=`), and has no citation
while the website's tiles stand in for the list.

What the Catalog's feed lacks (publisher, place, edition, ISBN) comes with the
holdings as `data-pf-index-cite`
(`Citation::fromMarc()`), and so do a finding aid's author and dates; the
theme's `index-search.js` adds the keys the row doesn't have. It also tells
Zotero when results change and builds the Export citations RIS file from the
same spans. `pf.call` (the call number) and `pf.kind` aren't COinS keys:
readers skip them, and the RIS file and printed list use them.

The Export citations card shows each program's logo once all eight files are in
the site's `libraries/citation-logos` folder: `zotero`, `endnote`, `fusion`
(EndNote Fusion, formerly RefWorks) and `mendeley`, each as `-light.svg` (for light pages) and `-dark.svg`. Until
then it sets their names in type. They're trademarks: never commit them here.
Each needs a `viewBox` and no ids or scripts, since they're printed inline.

A Discovery record with a DOI links to its doi.org address, which works for
anyone; the others link through the library's proxy. Never put a field from
`SearchSources::PRIVATE_FIELDS` in a citation.

## Install

The Palefire theme's `palefire/index-search` library must be deployed first.
`/v2*` already uses Palefire through the `palefire_for_v2_pages` theme rule.

```
drush en palefire_search
drush cr
```

In the `bento_search` index, turn on the processor **Archive records: finding aids and oral histories only** (Processors tab), then reindex. It leaves out the archive records the search never shows, such as Breaux Data, which were most of the index. It keeps every record type a source searches (finding aids and oral histories). Oral histories filter by series once `field_series` is in the index as a String.

## Oral history series

`src/OralHistorySeries.php` maps each abstract folder (`/sites/all/files/oralhistory/abstracts/<folder>/`) to the series name the site shows. The folder is what the Catalog and the site share: the Catalog's own series wording is uneven or missing. `scripts/import_oral_histories.php` adds an archive record for every abstract the Catalog links in a mapped folder that the site has no record for (title, PDF, series, and the Catalog's summary, interviewee and interviewer). It never changes existing records. From the site's web folder:

```
drush php:script modules/custom/palefire_search/scripts/import_oral_histories.php
drush php:script modules/custom/palefire_search/scripts/import_oral_histories.php -- apply=1
drush search-api:index bento_search
```

The first is a dry run. `folder=<name>` limits it to one series. To add a series, add its folder and name to the map first.

A series with no words lists every interview in it: `/v2/search?mode=special&source[]=oral_histories&refine[]=oral_histories:series:<name>`. The results heading names the series in place of the words, and the filters show every series with its total. No outside links, answer or notice, since those need words. `LocalSearch::browsesSeries()` decides it; `seriesCounts('oral_histories', '')` gives each series' total, which the theme's Oral History page (/v2/oralhistory, Browse by series) lists with these links. Any other search without words still shows the prompt.

To rename a series, change its name in the map, then run `scripts/sync_oral_history_series.php` the same way (dry run, then `-- apply=1`, then reindex). It sets each oral history record's Series from its abstract's folder, and fixes records without an abstract whose series is the same name written another way.

## Feedback

Under the results the page asks "Did you find what you needed?". Each answer links to the Webform `combined_search_feedback` (at `/v2/search/feedback`) with the search filled in. A Feedback link beside Search tips opens the same form from the top of the page, with no answer chosen, before a search too. The question and the link show only while that Webform exists and is open. `scripts/create_feedback_webform.php` makes it. From the site's web folder:

```
drush php:script modules/custom/palefire_search/scripts/create_feedback_webform.php
drush php:script modules/custom/palefire_search/scripts/create_feedback_webform.php -- apply=1 email=<group address>
```

The first is a dry run. `email=` is optional. An existing form is left alone unless `replace=1`. Its hidden fields (`search_terms`, `search_mode`, `result_count`, `sources_shown`, `filters_chosen`, `screen`, and the visitor's setup from the theme: `browser`, `os`, `viewport`, `display`, `settings`, `page_address`) and `found` and `looking_for` take their values from the address, so their keys must match the page's.

The theme opens the form in a drawer over the results: it fetches this page and posts the form itself, so the Webform keeps Ajax off (no jQuery). It also has an optional screenshot field (one PNG, JPG or WebP image, up to 5 MB), which is added only when the site has a private file directory. Responses are deleted after 365 days (`purge_days=N` changes that, `purge_days=0` keeps them). Honeypot, if enabled, runs without its time limit, since Yes followed quickly by Send is a real answer.

Responses are anonymous, and the form says so at the top: no IP address is kept (`form_remote_addr` off), and `palefire_search_webform_submission_presave()` saves each response without the signed-in account Webform would otherwise note, keeping only `signed_in` (yes or no), set there and never from the address. The setup fields are coarse on purpose: browser and system by name and major version, never the whole user-agent string. Only an email typed in the form identifies anyone. To show the notice on a form that already exists, run the script again with `replace=1` (responses are kept).

## Addresses

`/v2/search?q=&mode=all|research|website|special&source=&refine=&page=`

The old field name, `search_api_fulltext_bento`, also works as the search.

## Search operators

`src/SearchTerms.php` reads `AND`, `OR`, `NOT`, `-word`, `"phrases"` and `(groups)`, in capitals only, with AND and NOT binding tighter than OR. Local sources get nested Search API keys, and Discovery gets the search written out in its own syntax. Research Guides reads operators as words, so it gets the wanted words only, and the page says so. Local phrases match all their words in any order until the index's phrase setting is on.
