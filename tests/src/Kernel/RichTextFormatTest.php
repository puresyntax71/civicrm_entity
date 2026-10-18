<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Event;
use Drupal\civicrm_entity\Hook\RequirementsHooks;
use Drupal\editor\Entity\Editor;
use Drupal\filter\Entity\FilterFormat;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the text format of rich text from CiviCRM (punch list J6 and J39).
 *
 * The setting was empty on install, so rich text rendered through the
 * fallback format, which escapes HTML, and showed its tags: a new site takes
 * Basic HTML where there is one, and the status report tells a site that has
 * none chosen. With a format that has a text editor, a value holding markup
 * the format does not allow lost it on a save of its form, as the editor drops
 * it on loading; through the module's widget, unchanged too. Such a value is
 * edited as HTML, through that widget and core's.
 *
 * @see civicrm_entity_install()
 * @see \Drupal\civicrm_entity\Hook\FieldWidgetHooks::textFormatFormAlter()
 * @see \Drupal\civicrm_entity\Hook\RequirementsHooks::runtimeRequirements()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class RichTextFormatTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'editor',
    'editor_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The event whose description is edited.
   */
  private int $eventId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    // Plain text, the fallback format; the date formats of the event form.
    $this->installConfig(['system', 'filter']);
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();

    FilterFormat::create([
      'format' => 'basic_html',
      'name' => 'Basic HTML',
      'filters' => [
        'filter_html' => [
          'status' => TRUE,
          'settings' => ['allowed_html' => '<p> <strong> <em> <a href>'],
        ],
      ],
    ])->save();
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    foreach (['basic_html', 'full_html'] as $format) {
      Editor::create(['format' => $format, 'editor' => 'unicorn'])->save();
    }

    $this->eventId = (int) Event::create(FALSE)
      ->addValue('title', 'Described')
      ->addValue('event_type_id', 1)
      ->addValue('start_date', '2026-11-01 10:00:00')
      ->execute()
      ->first()['id'];

    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser([
      'use text format basic_html',
      'use text format full_html',
    ]));
  }

  /**
   * A text editor gets only a value whose markup its format allows.
   */
  #[DataProvider('modeProvider')]
  public function testEditorGetsOnlyWhatItKeeps(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $allowed = '<p>Plain <strong>bold</strong> and <a href="/x">a link</a></p>';
    $not = '<h1>Heading</h1><p>Plain <span style="color:red">red</span></p><table><tbody><tr><td>Cell</td></tr></tbody></table>';
    $cases = [
      'allowed markup' => ['basic_html', $allowed, TRUE],
      'markup the format does not allow' => ['basic_html', $not, FALSE],
      'a format without restrictions' => ['full_html', $not, TRUE],
      'no value' => ['basic_html', '', TRUE],
    ];
    // The module's widget, on a display never saved; core's, on a saved one.
    foreach (['civicrm_entity_textarea', 'text_textarea'] as $widget) {
      if ($widget === 'text_textarea') {
        $this->container->get('entity_display.repository')
          ->getFormDisplay('civicrm_event', 'civicrm_event')
          ->setComponent('description', ['type' => 'text_textarea'])
          ->save();
      }
      foreach ($cases as $case => [$format, $description, $editor]) {
        $this->config('civicrm_entity.settings')->set('filter_format', $format)->save();
        Event::update(FALSE)
          ->addWhere('id', '=', $this->eventId)
          ->addValue('description', $description)
          ->execute();
        $form = $this->eventForm();
        $element = $form['description']['widget'][0];
        $this->assertSame($widget, $this->container->get('entity_display.repository')->getFormDisplay('civicrm_event', 'civicrm_event')->getComponent('description')['type'], "$widget, $case: the widget.");

        $this->assertSame('text_format', $element['#type'], "$widget, $case: the description is rich text in $mode.");
        $this->assertSame($format, $element['format']['format']['#value'], "$widget, $case: the format.");
        $this->assertSame($editor, ($element['#editor'] ?? TRUE) !== FALSE, "$widget, $case: the editor.");
        $this->assertSame($description, (string) $element['value']['#value'], "$widget, $case: the value, as CiviCRM holds it.");
        $note = is_array($element['#description'] ?? NULL)
          ? (string) $this->container->get('renderer')->renderInIsolation($element['#description'])
          : (string) ($element['#description'] ?? '');
        $this->assertSame(!$editor, str_contains($note, 'Shown as HTML, as the <em class="placeholder">Basic HTML</em> editor would remove some of its markup.'), "$widget, $case: the note.");

        // Editor module attaches the editor as the element renders.
        $html = (string) $this->container->get('renderer')->renderInIsolation($form['description']);
        $this->assertSame($editor, str_contains($html, 'data-editor-for='), "$widget, $case: the rendered editor.");
      }
    }
  }

  /**
   * A new site takes Basic HTML; the status report tells one without a format.
   */
  public function testDefaultFormat(): void {
    $this->container->get('module_handler')->loadInclude('civicrm_entity', 'install');
    $settings = $this->config('civicrm_entity.settings');
    $requirements = fn(): array => $this->container->get(RequirementsHooks::class)->runtimeRequirements();

    $settings->set('filter_format', '')->save();
    $this->assertArrayHasKey('civicrm_entity_filter_format', $requirements(), 'An empty setting is reported.');
    $this->assertStringContainsString('Plain text', (string) $requirements()['civicrm_entity_filter_format']['description']);

    civicrm_entity_install(TRUE);
    $this->assertSame('', $this->config('civicrm_entity.settings')->get('filter_format'), 'A site installed from configuration keeps its setting.');
    civicrm_entity_install(FALSE);
    $this->assertSame('basic_html', $this->config('civicrm_entity.settings')->get('filter_format'));
    $this->assertArrayNotHasKey('civicrm_entity_filter_format', $requirements(), 'A chosen format is not reported.');

    $settings->set('filter_format', '')->save();
    FilterFormat::load('basic_html')->disable()->save();
    civicrm_entity_install(FALSE);
    $this->assertSame('', $this->config('civicrm_entity.settings')->get('filter_format'), 'Without Basic HTML, the setting stays empty.');
  }

  /**
   * Provides the backend modes.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * Builds the event's default form, from CiviCRM afresh.
   */
  private function eventForm(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_event');
    $storage->resetCache([$this->eventId]);
    $this->container->get('cache.civicrm_entity')->deleteAll();
    return $this->container->get('entity.form_builder')->getForm($storage->load($this->eventId), 'default');
  }

}
