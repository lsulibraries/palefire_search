<?php

namespace Drupal\palefire_search;

/**
 * A result as citation software reads it: a COinS context object.
 *
 * Zotero and others find these in the empty spans each result carries
 * (palefire-search-list.html.twig), and the theme's index-search.js builds the
 * Export citations file from the same ones. Each source describes its own
 * records, from the data it was given rather than the row's printed line.
 *
 * The keys are the ones Zotero's reader takes (parseContextObject() in
 * github.com/zotero/utilities/blob/master/openurl.js). What the standard has no
 * format for, such as an interview, goes as Dublin Core with Zotero's own name
 * for the type.
 */
final class Citation {

  /**
   * Who holds the archives, and where, for records that don't say.
   */
  public const ARCHIVE = 'LSU Libraries Special Collections';
  public const ARCHIVE_PLACE = 'Baton Rouge, La.';
  public const UNIVERSITY = 'Louisiana State University';

  /**
   * Types with a format of their own: format, genre, and the keys for the
   * title and for what the item is in.
   */
  private const FORMATS = [
    'journalArticle' => ['journal', 'article', 'rft.atitle', 'rft.jtitle'],
    'book' => ['book', 'book', 'rft.btitle', NULL],
    'bookSection' => ['book', 'bookitem', 'rft.atitle', 'rft.btitle'],
    'conferencePaper' => ['book', 'proceeding', 'rft.atitle', 'rft.btitle'],
    'report' => ['book', 'report', 'rft.btitle', NULL],
    'thesis' => ['dissertation', NULL, 'rft.title', NULL],
  ];

  /**
   * Words that mark a name with a comma as an organization's.
   */
  private const ORGANIZATION = '/\b(?:Inc|Ltd|Co|Corp|LLC|Company|Corporation|University|College|Library|Libraries|Department|Society|Association|Museum|Press|Committee|Commission|Office|Bureau|Institute|Center|Council)\b/u';

  /**
   * A context object, or '' without a title.
   *
   * @param array $item
   *   type (Zotero's name for it) and title; authors (people, "Last, First" or
   *   "First Last"), corporate (organizations) and contributors; container,
   *   publisher, place, edition, series, date, volume, issue, pages, isbn,
   *   issn, doi, url, degree, call (its call number) and kind (what the theme
   *   calls a web page: guide or database). All but type and title can be
   *   missing or empty.
   */
  public static function coins(array $item): string {
    $title = self::title((string) ($item['title'] ?? ''));
    if ($title === '') {
      return '';
    }
    $type = $item['type'] ?? 'document';
    [$format, $genre, $title_key, $container_key] = self::FORMATS[$type] ?? ['dc', NULL, 'rft.title', 'rft.source'];

    $url = str_replace(' ', '%20', trim((string) ($item['url'] ?? '')));
    $doi = self::doi((string) ($item['doi'] ?? ''));
    $pairs = [
      ['ctx_ver', 'Z39.88-2004'],
      ['rft_val_fmt', 'info:ofi/fmt:kev:mtx:' . $format],
      ['rft.genre', $genre],
      // Before anything else: it changes how the reader takes the rest.
      ['rft.type', $format === 'dc' ? $type : ''],
      ['rft_id', $doi !== '' ? 'info:doi/' . $doi : ''],
      ['rft_id', preg_match('#^https?://#i', $url) ? $url : ''],
      [$title_key, $title],
      [$container_key, $item['container'] ?? ''],
      ...self::creators($item),
      [$type === 'thesis' ? 'rft.inst' : 'rft.pub', $item['publisher'] ?? ''],
      ['rft.place', $item['place'] ?? ''],
      ['rft.edition', $item['edition'] ?? ''],
      ['rft.series', $item['series'] ?? ''],
      ['rft.degree', $item['degree'] ?? ''],
      ['rft.date', $item['date'] ?? ''],
      ['rft.volume', $item['volume'] ?? ''],
      ['rft.issue', $item['issue'] ?? ''],
      ['rft.pages', $item['pages'] ?? ''],
      ['rft.isbn', $item['isbn'] ?? ''],
      ['rft.issn', $item['issn'] ?? ''],
      // Not standard keys: readers pass over them, and the theme's export file
      // and printed list use them.
      ['pf.call', $item['call'] ?? ''],
      ['pf.kind', $item['kind'] ?? ''],
    ];
    return self::join($pairs);
  }

  /**
   * What a Catalog record's cataloging adds to its row's context object, as
   * more of the same pairs. index-search.js adds the keys the row lacks once
   * the holdings arrive.
   *
   * @param array $title
   *   The service's title, with its MARC entries.
   * @param bool $archive
   *   Whether it's an archive, whose dates can be in its title and whose
   *   publisher is the library.
   */
  public static function fromMarc(array $title, bool $archive): string {
    $fields = [];
    foreach ($title['BibliographicInfo']['MarcEntryInfo'] ?? [] as $entry) {
      $text = ResultText::clean((string) ($entry['text'] ?? ''));
      if ($text !== '') {
        $fields[(string) ($entry['entryID'] ?? '')][] = $text;
      }
    }
    $published = $fields['264'][0] ?? $fields['260'][0] ?? '';
    $place = $publisher = '';
    if (!$archive && str_contains($published, ':')) {
      [$place, $rest] = explode(':', $published, 2);
      $comma = strrpos($rest, ',');
      $publisher = $comma === FALSE ? $rest : substr($rest, 0, $comma);
    }
    $date = self::date($published);
    if ($date === '' && preg_match('/,\s*(?:circa |ca\. ?)?\[?\d{4}[^,]*$/u', $fields['245'][0] ?? '', $match)) {
      $date = self::date($match[0]);
    }
    return self::join([
      ...self::creators([
        'authors' => array_slice($fields['100'] ?? [], 0, 1),
        'corporate' => array_slice($fields['110'] ?? [], 0, 1),
      ]),
      ['rft.pub', trim($publisher, " \t,;:[]")],
      ['rft.place', trim($place, " \t,;:[]")],
      ['rft.edition', rtrim($fields['250'][0] ?? '', ' /,;:')],
      ['rft.date', $date],
      ['rft.isbn', self::isbn(implode(' ', $fields['020'] ?? []))],
    ]);
  }

  /**
   * People and organizations from one cataloged name.
   *
   * @return array
   *   authors or corporate, for coins().
   */
  public static function cataloged(string $name): array {
    $name = self::person($name);
    if ($name === '') {
      return [];
    }
    return !str_contains($name, ',') || preg_match(self::ORGANIZATION, $name) ? ['corporate' => [$name]] : ['authors' => [$name]];
  }

  /**
   * Who a web page credits: people, or an organization kept whole.
   *
   * @return array
   *   authors or corporate, for coins().
   */
  public static function credited(string $name): array {
    $name = ResultText::clean($name);
    return preg_match(self::ORGANIZATION, $name) ? ['corporate' => [$name]] : ['authors' => self::people($name)];
  }

  /**
   * The names in a typed list: "Smith, John; Doe, Jane", "Ann Lee and Bo Yu",
   * or "Ann Lee, Bo Yu". "Smith, John A." is one name.
   */
  public static function people(string $text): array {
    $text = ResultText::clean($text);
    $parts = preg_split('/\s*;\s*|\s+(?:and|&)\s+/u', $text) ?: [];
    $names = [];
    foreach ($parts as $part) {
      $pieces = array_filter(array_map('trim', explode(',', $part)), 'strlen');
      $whole = count(array_filter($pieces, static fn(string $piece): bool => str_contains($piece, ' ')));
      array_push($names, ...(count($pieces) > 1 && $whole === count($pieces) ? array_values($pieces) : [$part]));
    }
    return array_values(array_filter(array_map(self::person(...), $names), 'strlen'));
  }

  /**
   * A date as a citation gives it: a whole date, a span of years or a year.
   * '' without a year.
   */
  public static function date(string $text): string {
    return match (TRUE) {
      (bool) preg_match('/(?<!\d)\d{4}-\d{2}-\d{2}(?!\d)/', $text, $match) => $match[0],
      (bool) preg_match('/(?<!\d)(1\d{3}|20\d{2})\]?\s*[-–]\s*\[?(1\d{3}|20\d{2})(?!\d)/u', $text, $match) => $match[1] . '-' . $match[2],
      (bool) preg_match('/(?<!\d)(?:1\d{3}|20\d{2})(?!\d)/', $text, $match) => $match[0],
      default => '',
    };
  }

  /**
   * The first whole ISBN in a text, without hyphens, or ''.
   */
  public static function isbn(string $text): string {
    preg_match_all('/(?<![\dXx-])[\d][\d-]{8,15}[\dXx](?![\dXx-])/', $text, $matches);
    foreach ($matches[0] as $match) {
      $isbn = strtoupper(str_replace('-', '', $match));
      if (preg_match('/^(?:97[89]\d{10}|\d{9}[\dX])$/', $isbn)) {
        return $isbn;
      }
    }
    return '';
  }

  /**
   * A DOI without its address, or ''.
   */
  public static function doi(string $text): string {
    return preg_match('#10\.\d{4,9}/\S+#', $text, $match) ? rtrim($match[0], '.,;') : '';
  }

  /**
   * A title without a cataloger's marks: " : " before a subtitle, the kind of
   * material in brackets, and the closing period some services add.
   */
  private static function title(string $title): string {
    $title = ResultText::clean($title);
    $title = preg_replace('/\s*\[(?:electronic resource|microform|microfilm|manuscript|sound recording|videorecording|cartographic material)[^\]]*\]/iu', '', $title) ?? $title;
    $title = preg_replace('/\s+:\s+/u', ': ', $title) ?? $title;
    return trim(preg_replace('/(?<=[\p{Ll}\d)]{2})\.$/u', '', $title) ?? $title);
  }

  /**
   * A name without its dates, fuller form, role or address.
   */
  private static function person(string $name): string {
    $name = ResultText::clean($name);
    $name = preg_replace([
      '#\s*https?://\S+#u',
      '/\s*\([^)]*\)/u',
      '/,?\s+(?:active|approximately|born|died|b\.|d\.|ca\.|circa|fl\.)\s+\d{3,4}.*$/iu',
      '/,\s*\d{3,4}\??\s*-.*$/u',
      '/,?\s+(?:author|editor|interviewee|interviewer|compiler|creator|collector|translator|illustrator|photographer|composer|issuing body)\.?$/iu',
    ], '', $name) ?? $name;
    $name = trim($name, " \t,;");
    // A period stays after an initial or a short form: Long, Huey P.
    return preg_replace('/(?<=\p{Ll}{3})(?<!\bInc)(?<!\bLtd)\.$/u', '', $name) ?? $name;
  }

  /**
   * Everyone named, as pairs, each once.
   */
  private static function creators(array $item): array {
    $pairs = [];
    foreach (['rft.au' => 'authors', 'rft.aucorp' => 'corporate', 'rft.contributor' => 'contributors'] as $key => $group) {
      foreach (array_unique(array_map(self::person(...), $item[$group] ?? [])) as $name) {
        $pairs[] = [$key, $name];
      }
    }
    return $pairs;
  }

  /**
   * Pairs as one string, without the empty ones.
   */
  private static function join(array $pairs): string {
    $parts = [];
    foreach ($pairs as [$key, $value]) {
      $value = trim((string) $value);
      if ($key !== NULL && $value !== '') {
        $parts[] = $key . '=' . rawurlencode($value);
      }
    }
    return implode('&', $parts);
  }

}
