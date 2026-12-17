<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use AcceptanceTester;

/** Exercise the administrator's webhook configuration without sending a delivery. */
final class WebhooksCest
{
    private ?bool $webhooksWereEnabled = null;
    private ?int $webhookId = null;

    public function _before(AcceptanceTester $I): void
    {
        $I->loginToWordPress();
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=features');
        $selector = '[data-feature="webhooks"] input[type="checkbox"]';
        $this->webhooksWereEnabled = (bool) $I->executeJS('return document.querySelector(arguments[0]).checked', [$selector]);
        if (!$this->webhooksWereEnabled) {
            $I->checkOption($selector);
            $I->click('Save Feature Settings');
            $I->waitForText('Feature settings saved.', 10, '.notice-success');
        }
    }

    public function _after(AcceptanceTester $I): void
    {
        if ($this->webhookId !== null) {
            $db = $I->getModule('Db')->_getDbh();
            $db->prepare('DELETE FROM wp_pausatf_webhook_logs WHERE webhook_id = ?')->execute([$this->webhookId]);
            $db->prepare('DELETE FROM wp_pausatf_webhooks WHERE id = ?')->execute([$this->webhookId]);
            $this->webhookId = null;
        }

        if ($this->webhooksWereEnabled !== null) {
            $I->amOnPage('/wp-admin/admin.php?page=pausatf-results-settings&tab=features');
            $selector = '[data-feature="webhooks"] input[type="checkbox"]';
            $currentlyEnabled = (bool) $I->executeJS('return document.querySelector(arguments[0]).checked', [$selector]);
            if ($currentlyEnabled !== $this->webhooksWereEnabled) {
                $this->webhooksWereEnabled ? $I->checkOption($selector) : $I->uncheckOption($selector);
                $I->click('Save Feature Settings');
                $I->waitForText('Feature settings saved.', 10, '.notice-success');
            }
            $this->webhooksWereEnabled = null;
        }
    }

    public function administratorsCanAddEditPauseAndResumeWebhooks(AcceptanceTester $I): void
    {
        $name = str_repeat('é', 128) . ' ' . bin2hex(random_bytes(5));
        $I->amOnPage('/wp-admin/admin.php?page=pausatf-webhooks');
        $I->waitForElementVisible('#webhook-secret', 10);
        $secret = $I->grabValueFrom('#webhook-secret');
        $url = rtrim((string) $I->grabFromDatabase('wp_options', 'option_value', ['option_name' => 'home']), '/') . '/pausatf-webhook-test';
        \PHPUnit\Framework\Assert::assertSame(32, strlen($secret));
        $I->fillField('#webhook-name', $name);
        $I->fillField('#webhook-url', $url);
        $I->checkOption('#pausatf-webhook-event-resultcreated');
        $I->assertVisibleControlsAreAccessible('.wrap', '#webhook-secret', 'Webhook settings');
        $I->assertNoAxeViolations('.wrap', '#webhook-secret', 'Webhook settings');
        $I->click('Add Webhook');
        $I->waitForElementVisible('.wrap .notice', 10);
        $notice = trim($I->grabTextFrom('.wrap .notice'));
        \PHPUnit\Framework\Assert::assertSame('Webhook added.', $notice);
        $I->seeElement('.wrap [role="status"]');

        $id = $I->grabFromDatabase('wp_pausatf_webhooks', 'id', ['name' => $name]);
        \PHPUnit\Framework\Assert::assertIsNumeric($id);
        $this->webhookId = (int) $id;
        $I->seeInDatabase('wp_pausatf_webhooks', [
            'id' => $this->webhookId,
            'url' => $url,
            'secret' => $secret,
            'events' => '["result.created"]',
            'is_active' => 1,
        ]);
        $delivery = $I->haveInDatabase('wp_pausatf_webhook_logs', [
            'webhook_id' => $this->webhookId,
            'event' => 'result.created',
            'payload' => '{"event":"result.created"}',
            'status' => 'success',
            'attempts' => 1,
        ]);

        $row = 'tr[data-webhook-id="' . $this->webhookId . '"]';
        $I->assertVisibleControlsAreAccessible('.wrap', $row, 'Registered webhooks');
        $I->assertNoAxeViolations('.wrap', $row, 'Registered webhooks');
        $I->click('.edit-webhook', $row);
        $I->seeInField('#webhook-name', $name);
        $I->seeInField('#webhook-secret', '');
        $I->fillField('#webhook-name', $name . ' updated');
        $I->fillField('#webhook-secret', 'rotated-test-secret');
        $I->click('Save Webhook');
        $I->waitForText('Webhook settings saved.', 10, '[role="status"]');
        $I->seeInDatabase('wp_pausatf_webhooks', [
            'id' => $this->webhookId,
            'name' => $name . ' updated',
            'secret' => 'rotated-test-secret',
            'is_active' => 1,
        ]);

        $row = 'tr[data-webhook-id="' . $this->webhookId . '"]';
        $I->click('Pause', $row);
        $I->waitForText('Webhook paused.', 10, '[role="status"]');
        $I->seeInDatabase('wp_pausatf_webhooks', ['id' => $this->webhookId, 'is_active' => 0]);
        $I->assertNoAxeViolations('.wrap', $row, 'Paused webhook');
        $I->seeInDatabase('wp_pausatf_webhook_logs', [
            'id' => $delivery,
            'webhook_id' => $this->webhookId,
            'status' => 'success',
        ]);
        $I->click('Activate', $row);
        $I->waitForText('Webhook activated.', 10, '[role="status"]');
        $I->seeInDatabase('wp_pausatf_webhooks', ['id' => $this->webhookId, 'is_active' => 1]);
    }
}
