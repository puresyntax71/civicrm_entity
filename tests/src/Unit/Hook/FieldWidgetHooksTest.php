<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Hook;

use Drupal\civicrm_entity\Hook\FieldWidgetHooks;
use Drupal\filter\Plugin\Filter\FilterHtml;
use Drupal\filter\Plugin\Filter\FilterHtmlEscape;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which rich text values are left to a text editor (punch list J39).
 *
 * A text editor drops the markup its format does not allow, so a value with
 * any is edited as HTML. The restrictions are core's own, from the filters.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Hook\FieldWidgetHooks
 */
#[Group('civicrm_entity')]
final class FieldWidgetHooksTest extends UnitTestCase {

  /**
   * Standard's Basic HTML, with a class whose values are listed.
   */
  private const string BASIC_HTML = '<br> <p class="text-align-* lead"> <h2 id> <h3 id> <cite> <a hreflang href> <ul type> <ol start type> <strong> <em> <code> <li> <img src alt data-entity-uuid data-entity-type height width data-caption data-align>';

  /**
   * A value fits a format when the format allows all of its markup.
   *
   * @covers ::allowsMarkup
   */
  #[DataProvider('markupProvider')]
  public function testAllowsMarkup(string $html, bool $basic, bool $escaped): void {
    $filter = new FilterHtml(['settings' => ['allowed_html' => self::BASIC_HTML]], 'filter_html', ['provider' => 'filter']);
    $this->assertSame($basic, FieldWidgetHooks::allowsMarkup($html, $filter->getHTMLRestrictions()), 'Basic HTML');
    $escape = new FilterHtmlEscape([], 'filter_html_escape', ['provider' => 'filter']);
    $this->assertSame($escaped, FieldWidgetHooks::allowsMarkup($html, $escape->getHTMLRestrictions()), 'Plain text');
    $this->assertTrue(FieldWidgetHooks::allowsMarkup($html, FALSE), 'A format without restrictions allows everything.');
  }

  /**
   * Provides values, and whether Basic HTML and plain text allow them.
   */
  public static function markupProvider(): array {
    return [
      'text' => ["Line one\nLine two", TRUE, TRUE],
      'empty' => ['', TRUE, TRUE],
      'allowed elements' => [
        '<p>Plain <strong>bold</strong> <em>and</em> <a href="/x">a link</a></p><ul><li>One</li></ul>',
        TRUE,
        FALSE,
      ],
      'allowed attributes' => ['<h2 id="top">Top</h2><ol start="3" type="a"><li>Three</li></ol>', TRUE, FALSE],
      'an attribute everywhere' => ['<p lang="fr" dir="rtl">Bonjour</p>', TRUE, FALSE],
      'listed values' => ['<p class="lead text-align-center">Centred</p>', TRUE, FALSE],
      'an element not allowed' => ['<h1>Heading</h1>', FALSE, FALSE],
      'an element CKEditor would convert' => ['<p><b>bold</b></p>', FALSE, FALSE],
      'a table' => ['<table><tbody><tr><td>Cell</td></tr></tbody></table>', FALSE, FALSE],
      'an attribute not allowed' => ['<p id="intro">Intro</p>', FALSE, FALSE],
      'style, forbidden everywhere' => ['<p>Plain <strong style="color:red">red</strong></p>', FALSE, FALSE],
      'an event handler' => ['<p onclick="go()">Go</p>', FALSE, FALSE],
      'a value not listed' => ['<p class="lead fancy">Fancy</p>', FALSE, FALSE],
      'a direction not listed' => ['<p dir="auto">Auto</p>', FALSE, FALSE],
    ];
  }

  /**
   * Forbidden elements are refused when no list of allowed ones is given.
   *
   * @covers ::allowsMarkup
   */
  public function testForbiddenTags(): void {
    $restrictions = ['forbidden_tags' => ['script']];
    $this->assertTrue(FieldWidgetHooks::allowsMarkup('<h1 style="x">Any</h1>', $restrictions));
    $this->assertFalse(FieldWidgetHooks::allowsMarkup('<p>Run</p><script>go()</script>', $restrictions));
  }

}
