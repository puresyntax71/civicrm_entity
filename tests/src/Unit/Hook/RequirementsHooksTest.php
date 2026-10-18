<?php

namespace Drupal\Tests\civicrm_entity\Unit\Hook;

use Drupal\civicrm_entity\Hook\RequirementsHooks;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\filter\FilterFormatInterface;
use Drupal\filter\FilterFormatRepositoryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the status report entries for the compatibility layer.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Hook\RequirementsHooks
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class RequirementsHooksTest extends UnitTestCase {

  /**
   * Configuration names that only civicrm_entity_bundles can satisfy.
   *
   * The third names the default bundle, which every CiviCRM Entity type has
   * whether or not the submodule is enabled, so it is not evidence of anything.
   */
  private const array BUNDLE_SCOPED_CONFIG = [
    'core.entity_form_display.civicrm_activity.meeting.default',
    'field.field.civicrm_event.conference.field_ce_venue_notes',
    'core.entity_view_display.civicrm_contact.civicrm_contact.default',
  ];

  /**
   * The backend mode is always reported, whichever mode is configured.
   *
   * @covers ::runtimeRequirements
   */
  #[DataProvider('backendModeProvider')]
  public function testBackendModeIsReported(?string $mode, string $expected): void {
    $requirements = $this->hooks(['api_backend' => $mode])->runtimeRequirements();

    $entry = $requirements['civicrm_entity_api_backend'];
    $this->assertSame($expected, (string) $entry['value']);
    $this->assertSame(RequirementSeverity::Info, $entry['severity']);
  }

  /**
   * Provides configured modes and their labels.
   */
  public static function backendModeProvider(): array {
    return [
      'api3' => ['api3', 'API3 compatibility mode'],
      'auto' => ['auto', 'Automatic compatibility routing'],
      'unset falls back to api3' => [NULL, 'API3 compatibility mode'],
      'native' => ['api4_native', 'API4 native mode'],
    ];
  }

  /**
   * Native mode warns that base-field identity is not frozen.
   *
   * The compatibility modes use live API3 metadata. Native mode uses API4
   * field names and types, and the report explains that schema choice.
   *
   * Info, not Warning: `api4_native` is what config/install ships, so a
   * warning here would fire on every fresh site, about its own default, with
   * nothing an administrator could do to clear it. The severity is asserted
   * rather than left loose because that is the whole distinction -- the entry
   * has to keep saying the schema is not frozen without calling it a fault.
   *
   * @covers ::runtimeRequirements
   */
  public function testNativeModeReportsSchemaIsNotFrozen(): void {
    $requirements = $this->hooks(['api_backend' => 'api4_native'])->runtimeRequirements();

    $this->assertArrayHasKey('civicrm_entity_api4_native', $requirements);
    $entry = $requirements['civicrm_entity_api4_native'];
    $this->assertSame(RequirementSeverity::Info, $entry['severity']);
    $this->assertStringContainsString('API4 field names', (string) $entry['description']);
    $this->assertStringContainsString('new installation', (string) $entry['description']);
  }

  /**
   * The other modes do not carry the native-schema warning.
   *
   * @covers ::runtimeRequirements
   */
  #[DataProvider('compatibilityModeProvider')]
  public function testCompatibilityModesDoNotWarnAboutSchema(string $mode): void {
    $requirements = $this->hooks(['api_backend' => $mode])->runtimeRequirements();

    $this->assertArrayNotHasKey('civicrm_entity_api4_native', $requirements);
  }

  /**
   * Provides the two modes which present the API3-compatible schema.
   */
  public static function compatibilityModeProvider(): array {
    return [
      'auto' => ['auto'],
      'api3' => ['api3'],
    ];
  }

  /**
   * Enforcing CiviCRM permissions raises a warning explaining the cost.
   *
   * This is the safety net for the largest behavioural difference between the
   * backends, so the warning has to say what gets denied.
   *
   * @covers ::runtimeRequirements
   */
  public function testPermissionEnforcementWarns(): void {
    $requirements = $this->hooks([
      'api_backend' => 'auto',
      'check_permissions' => TRUE,
    ])->runtimeRequirements();

    $this->assertArrayHasKey('civicrm_entity_check_permissions', $requirements);
    $entry = $requirements['civicrm_entity_check_permissions'];
    $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
    foreach (['Anonymous', 'cron'] as $mentioned) {
      $this->assertStringContainsString($mentioned, (string) $entry['description']);
    }
  }

  /**
   * No warning when enforcement is off, or when it cannot apply.
   *
   * @covers ::runtimeRequirements
   */
  #[DataProvider('noWarningProvider')]
  public function testNoPermissionWarning(string $mode, bool $enforce, string $why): void {
    $requirements = $this->hooks([
      'api_backend' => $mode,
      'check_permissions' => $enforce,
    ])->runtimeRequirements();

    $this->assertArrayNotHasKey('civicrm_entity_check_permissions', $requirements, $why);
  }

  /**
   * Provides configurations which must not warn.
   */
  public static function noWarningProvider(): array {
    return [
      'off in auto' => ['auto', FALSE, 'Enforcement is off, so nothing is denied.'],
      'on in api3' => ['api3', TRUE, 'API3 never checks permissions, so the setting cannot apply.'],
      'off in api3' => ['api3', FALSE, 'Nothing to report.'],
    ];
  }

  /**
   * An integration whose dependencies are all present is reported.
   *
   * @covers ::getAvailableIntegrations
   */
  public function testAvailableIntegrationsAreReported(): void {
    $hooks = $this->hooks(
      ['api_backend' => 'api3'],
      ['rules', 'typed_data', 'search_api'],
    );

    $available = $hooks->getAvailableIntegrations();

    $this->assertContains('civicrm_entity_rules', $available);
    $this->assertContains('civicrm_entity_search_api', $available);
    $this->assertNotContains(
      'civicrm_entity_vbo',
      $available,
      'views_bulk_operations is absent, so the VBO integration is not suggested.',
    );
    $this->assertSame(
      RequirementSeverity::Info,
      $hooks->runtimeRequirements()['civicrm_entity_integrations']['severity'],
    );
  }

  /**
   * An already-enabled integration is not suggested again.
   *
   * @covers ::getAvailableIntegrations
   */
  public function testEnabledIntegrationsAreNotSuggested(): void {
    $available = $this->hooks(
      ['api_backend' => 'api3'],
      ['rules', 'typed_data', 'civicrm_entity_rules'],
    )->getAvailableIntegrations();

    $this->assertNotContains('civicrm_entity_rules', $available);
  }

  /**
   * With nothing installable there is no integrations entry at all.
   *
   * @covers ::runtimeRequirements
   */
  public function testNoIntegrationsEntryWhenNoneAvailable(): void {
    $requirements = $this->hooks(['api_backend' => 'api3'])->runtimeRequirements();

    $this->assertArrayNotHasKey('civicrm_entity_integrations', $requirements);
  }

  /**
   * Bundle-scoped configuration warns while the bundles module is off.
   *
   * Not a nicety. Without civicrm_entity_bundles the entity types have a single
   * bundle named after the type, so a display or field scoped to `meeting` has
   * no bundle to attach to and never loads. The site looks like it lost the
   * configuration rather than a module.
   *
   * @covers ::runtimeRequirements
   * @covers ::getBundleScopedConfigurationMessage
   */
  public function testBundleScopedConfigurationIsReported(): void {
    $requirements = $this->hooks([], [], self::BUNDLE_SCOPED_CONFIG)->runtimeRequirements();

    $entry = $requirements['civicrm_entity_bundles_required'];
    $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
    $description = (string) $entry['description'];
    $this->assertStringContainsString('civicrm_activity (meeting)', $description);
    $this->assertStringContainsString('civicrm_event (conference)', $description);
    $this->assertStringContainsString('drush en civicrm_entity_bundles', $description);
    // The default bundle is the entity type ID, and naming it is not a use of
    // bundles at all.
    $this->assertStringNotContainsString('civicrm_contact', $description);
  }

  /**
   * Nothing to warn about once the module is enabled.
   *
   * @covers ::getBundleScopedConfigurationMessage
   */
  public function testBundleScopedConfigurationIsSilentWhenEnabled(): void {
    $hooks = $this->hooks([], ['civicrm_entity_bundles'], self::BUNDLE_SCOPED_CONFIG);

    $this->assertNull($hooks->getBundleScopedConfigurationMessage());
    $this->assertArrayNotHasKey('civicrm_entity_bundles_required', $hooks->runtimeRequirements());
  }

  /**
   * A site with no bundle-scoped configuration is not nagged.
   *
   * @covers ::getBundleScopedConfiguration
   */
  public function testNoBundleScopedConfigurationAddsNoEntry(): void {
    $hooks = $this->hooks([], [], [
      'core.entity_view_display.civicrm_contact.civicrm_contact.default',
      'core.entity_form_display.civicrm_activity.civicrm_activity.default',
      'field.field.civicrm_event.civicrm_event.field_ce_notes',
    ]);

    $this->assertSame([], $hooks->getBundleScopedConfiguration());
    $this->assertArrayNotHasKey('civicrm_entity_bundles_required', $hooks->runtimeRequirements());
  }

  /**
   * The scan reports every entity type's bundles, sorted and deduplicated.
   *
   * @covers ::getBundleScopedConfiguration
   */
  public function testGetBundleScopedConfiguration(): void {
    $hooks = $this->hooks([], [], [
      ...self::BUNDLE_SCOPED_CONFIG,
      // The same bundle reached through a second configuration object.
      'core.entity_view_display.civicrm_activity.meeting.default',
      'core.entity_form_display.civicrm_activity.phone_call.default',
    ]);

    $this->assertSame([
      'civicrm_activity' => ['meeting', 'phone_call'],
      'civicrm_event' => ['conference'],
    ], $hooks->getBundleScopedConfiguration());
  }

  /**
   * A site with no text format chosen is told its rich text shows its tags.
   *
   * Punch list J6: the fallback format escapes HTML. A new site gets Basic
   * HTML where there is one, and one upgraded from 4.0.x keeps its setting.
   * Only a choice clears the warning, so there is none without one to make.
   *
   * @covers ::runtimeRequirements
   */
  #[DataProvider('textFormatProvider')]
  public function testUnchosenTextFormatWarns(?string $setting, array $formats, bool $warns): void {
    $requirements = $this->hooks(['filter_format' => $setting], formats: $this->formats($formats))->runtimeRequirements();

    $this->assertSame($warns, isset($requirements['civicrm_entity_filter_format']));
    if ($warns) {
      $entry = $requirements['civicrm_entity_filter_format'];
      $this->assertSame(RequirementSeverity::Warning, $entry['severity']);
      $this->assertStringContainsString('Plain text', (string) $entry['description']);
      $this->assertStringContainsString('/admin/structure/civicrm-entity/settings', (string) $entry['description']);
    }
  }

  /**
   * Provides settings, formats with their restrictions, and the outcome.
   *
   * The first format is the fallback.
   */
  public static function textFormatProvider(): array {
    $escape = ['allowed' => []];
    $basic = ['allowed' => ['p' => FALSE, '*' => ['style' => FALSE]]];
    return [
      'not chosen' => ['', ['plain_text' => $escape, 'basic_html' => $basic], TRUE],
      'unset' => [NULL, ['plain_text' => $escape, 'basic_html' => $basic], TRUE],
      'chosen' => ['basic_html', ['plain_text' => $escape, 'basic_html' => $basic], FALSE],
      'plain text chosen' => ['plain_text', ['plain_text' => $escape, 'basic_html' => $basic], FALSE],
      'nothing else to choose' => ['', ['plain_text' => $escape], FALSE],
      'a fallback that does not escape' => ['', ['plain_text' => FALSE, 'basic_html' => $basic], FALSE],
    ];
  }

  /**
   * A format repository holding formats with the given HTML restrictions.
   *
   * The first is the fallback format.
   */
  private function formats(array $restrictions): FilterFormatRepositoryInterface {
    $formats = [];
    foreach ($restrictions as $id => $restriction) {
      $format = $this->createStub(FilterFormatInterface::class);
      $format->method('getHtmlRestrictions')->willReturn($restriction);
      $format->method('label')->willReturn(ucfirst(str_replace('_', ' ', $id)));
      $formats[$id] = $format;
    }
    $repository = $this->createStub(FilterFormatRepositoryInterface::class);
    $repository->method('getAllFormats')->willReturn($formats);
    $repository->method('getFallbackFormatId')->willReturn(array_key_first($formats));
    return $repository;
  }

  /**
   * Builds the hook class over stubbed configuration and module state.
   */
  private function hooks(array $settings, array $enabled = [], array $configNames = [], ?FilterFormatRepositoryInterface $formats = NULL): RequirementsHooks {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(
      static fn(string $key): mixed => $settings[$key] ?? NULL,
    );
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $configFactory->method('listAll')->willReturnCallback(
      static fn(string $prefix): array => array_values(array_filter(
        $configNames,
        static fn(string $name): bool => str_starts_with($name, $prefix),
      )),
    );

    $moduleHandler = $this->createStub(ModuleHandlerInterface::class);
    $moduleHandler->method('moduleExists')->willReturnCallback(
      static fn(string $module): bool => in_array($module, $enabled, TRUE),
    );

    $extensionList = $this->createStub(ModuleExtensionList::class);
    $extensionList->method('exists')->willReturn(TRUE);

    $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
    $urlGenerator->method('generateFromRoute')->willReturn('/admin/structure/civicrm-entity/settings');

    $hooks = new RequirementsHooks($configFactory, $moduleHandler, $extensionList, $urlGenerator, NULL, $formats);
    $hooks->setStringTranslation($this->getStringTranslationStub());
    return $hooks;
  }

}
