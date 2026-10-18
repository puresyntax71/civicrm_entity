<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity_vbo\Unit;

use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity_vbo\Plugin\Action\CivicrmContactAddToGroup;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\views_bulk_operations\Action\ViewsBulkOperationsActionBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests that a failed "Add Contact to Group" is reported (punch list J23).
 *
 * Views Bulk Operations is optional and, at the time of writing, has no
 * Drupal 12 release; the run skips without it.
 */
#[Group('civicrm_entity')]
#[RequiresMethod(ViewsBulkOperationsActionBase::class, 'executeMultiple')]
final class CivicrmContactAddToGroupTest extends TestCase {

  /**
   * A failed add is logged and shown, not swallowed.
   */
  public function testFailureIsReported(): void {
    $api = $this->createStub(CiviCrmApiInterface::class);
    $api->method('save')->willThrowException(new \RuntimeException('No such group'));
    $api->method('getSingle')->willReturn(['title' => 'Volunteers']);

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('error')
      ->with($this->stringContains('Could not add contact'), $this->callback(static fn(array $context) => $context['@message'] === 'No such group' && $context['@id'] === 28));
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->never())->method('addMessage');
    $messenger->expects($this->once())->method('addError');

    $this->execute($api, $logger, $messenger);
  }

  /**
   * A successful add says so.
   */
  public function testSuccessIsShown(): void {
    $api = $this->createStub(CiviCrmApiInterface::class);
    $api->method('getSingle')->willReturn(['title' => 'Volunteers']);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->never())->method('error');
    $messenger = $this->createMock(MessengerInterface::class);
    $messenger->expects($this->once())->method('addMessage');
    $messenger->expects($this->never())->method('addError');

    $this->execute($api, $logger, $messenger);
  }

  /**
   * Runs the action for contact 28 and group 5.
   */
  private function execute(CiviCrmApiInterface $api, LoggerInterface $logger, MessengerInterface $messenger): void {
    $action = new CivicrmContactAddToGroup(['selected_group' => 5], 'civicrm_contact_add_to_group', [], $api, $logger);
    $action->setMessenger($messenger);
    $translation = $this->createStub(TranslationInterface::class);
    $translation->method('translateString')->willReturnCallback(static fn($markup) => $markup->getUntranslatedString());
    $action->setStringTranslation($translation);
    $contact = $this->createStub(EntityInterface::class);
    $contact->method('id')->willReturn(28);
    $contact->method('label')->willReturn('Ada Lovelace');
    $action->execute($contact);
  }

}
