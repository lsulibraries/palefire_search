<?php

namespace Drupal\palefire_search;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Render\Markup;

/**
 * Turns source text into safe text for a result row.
 */
final class ResultText {

  /**
   * Longest summary, in characters.
   */
  private const SUMMARY_LENGTH = 240;

  /**
   * A form's starter text, saved by editors who left it in place. Not content.
   */
  private const PLACEHOLDERS = ['Enter short description here.'];

  /**
   * Longest whole text (paragraphs()), a guard against an unusually long one.
   */
  private const WHOLE_LENGTH = 1600;

  /**
   * Between paragraphs in plain text; highlight() makes it a break.
   */
  private const BREAK = "\x03";

  /**
   * Plain text from HTML, or from a service's encoded HTML.
   */
  public static function clean(?string $text): string {
    $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // Encoded twice by some services, so a tag can only show up after decoding.
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    // A space where a block ends, or list items would run together as one word.
    $text = strip_tags(preg_replace('#</?(p|div|li|ul|ol|br|h[1-6]|tr|td|blockquote)\b#i', ' $0', $text) ?? $text);
    return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
  }

  /**
   * Whether text is a form's starter text rather than content.
   */
  public static function isPlaceholder(string $text): bool {
    return in_array(trim($text), self::PLACEHOLDERS, TRUE);
  }

  /**
   * The whole text as plain paragraphs (BREAK between), or ''.
   *
   * A list item or line counts as a paragraph, so a list keeps its lines.
   */
  public static function paragraphs(?string $text): string {
    $text = html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parts = preg_split('#<(?:/p|/div|/li|br\s*/?|/h[1-6]|/blockquote|/tr)\s*>|\R\s*\R#i', $text) ?: [$text];
    $parts = array_values(array_filter(array_map([self::class, 'clean'], $parts), static fn(string $part): bool => $part !== '' && !self::isPlaceholder($part)));
    $whole = implode(self::BREAK, $parts);
    if (mb_strlen($whole) <= self::WHOLE_LENGTH) {
      return $whole;
    }
    $cut = mb_substr($whole, 0, self::WHOLE_LENGTH);
    $space = mb_strrpos($cut, ' ');
    return rtrim($space ? mb_substr($cut, 0, $space) : $cut, " ,;:." . self::BREAK) . '…';
  }

  /**
   * Shortens plain text at a word, marking that it was cut.
   */
  public static function summary(?string $text): string {
    $text = self::clean($text);
    if (self::isPlaceholder($text)) {
      return '';
    }
    if (mb_strlen($text) <= self::SUMMARY_LENGTH) {
      return $text;
    }
    $cut = mb_substr($text, 0, self::SUMMARY_LENGTH);
    $space = mb_strrpos($cut, ' ');
    return rtrim($space ? mb_substr($cut, 0, $space) : $cut, " ,;:.") . '…';
  }

  /**
   * A finding aid's or oral history abstract's PDF on this site, as a site path,
   * or NULL for any other address.
   *
   * Links to them may name http:// or www. The path keeps its own encoding,
   * such as %20 for a space.
   */
  public static function archivePdf(string $url): ?string {
    if (!preg_match('#^(?:https?://(?:www\.)?lib\.lsu\.edu)?(/sites/(?:default/files/sc/findaid|all/files/oralhistory)/[^?\#"<>,\\\\]+\.pdf)$#i', trim($url), $match)) {
      return NULL;
    }
    return str_contains($match[1], '..') ? NULL : $match[1];
  }

  /**
   * An address that's safe in an href: web addresses and site paths only.
   */
  public static function url(string $url): string {
    $url = trim($url);
    return preg_match('#^(https?://|/(?!/))#i', $url) ? $url : '#';
  }

  /**
   * Whether an address goes through the library's proxy, which asks anyone
   * off campus to sign in with their LSU account.
   */
  public static function needsLogin(string $url): bool {
    return (bool) preg_match('#^https?://([^/?]+\.)?libezp\.lib\.lsu\.edu([/?]|$)#i', $url);
  }

  /**
   * Escapes plain text and marks the searched words at their starts.
   *
   * Works on plain text, never rendered HTML, so a word can't land inside a
   * tag or an attribute. Marks go in as placeholders before escaping, so a
   * search for "amp" can't mark the inside of an &amp;.
   *
   * Empty text comes back as '', because Markup::create() returns that as is.
   */
  public static function highlight(string $text, array $words): MarkupInterface|string {
    usort($words, static fn(string $a, string $b): int => mb_strlen($b) - mb_strlen($a));
    $words = array_map(self::wordPattern(...), $words);
    if ($words) {
      $marked = preg_replace('/(?<![\p{L}\p{N}])(' . implode('|', $words) . ')/iu', "\x01$1\x02", $text);
      // A bad UTF-8 sequence gives NULL: keep the text, unmarked.
      $text = $marked ?? $text;
    }
    $safe = strtr(Html::escape($text), ["\x01" => '<mark>', "\x02" => '</mark>', self::BREAK => '<span class="pf-index-row__break"></span>']);
    return Markup::create($safe);
  }

  /**
   * A row's line of authors, dates and call number, marked like its title. A
   * phrase also marks a name turned around: "isaac asimov" marks Asimov, Isaac.
   */
  public static function highlightLine(string $text, array $words): MarkupInterface|string {
    foreach ($words as $word) {
      $parts = preg_split('/[^\p{L}\p{N}]+/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];
      if (count($parts) > 1) {
        $words[] = implode(' ', [array_pop($parts), ...$parts]);
      }
    }
    return self::highlight(self::clean($text), $words);
  }

  /**
   * A searched word as a pattern. A phrase is its words in order, with any
   * spaces or punctuation between them: "artists' books" marks artists’ books.
   */
  public static function wordPattern(string $word): string {
    $parts = preg_split('/[^\p{L}\p{N}]+/u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [$word];
    return implode('[^\p{L}\p{N}]+', array_map(static fn(string $part): string => preg_quote($part, '/'), $parts));
  }

  /**
   * A cover's address, over https so a secure page has no mixed content, or
   * NULL. One that doesn't answer over https is removed by the page's script.
   */
  public static function imageUrl(string $url): ?string {
    $url = trim($url);
    if (str_starts_with($url, '//')) {
      $url = 'https:' . $url;
    }
    $url = preg_replace('#^http://#i', 'https://', $url);
    return preg_match('#^(https://|/[^/])#i', $url) ? $url : NULL;
  }

}
