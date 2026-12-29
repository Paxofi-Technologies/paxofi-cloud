<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Runs only when PAXOFICLOUD_INTEGRATION=1 and real MySQL/Redis are provided
 * through DB_DSN, DB_USERNAME, DB_PASSWORD and REDIS_HOST (CI job
 * "Integration (MySQL 8.4, Redis 7)"). Never point this at a shared database:
 * it drops and recreates tables.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('PAXOFICLOUD_INTEGRATION') !== '1') {
            self::markTestSkipped('Set PAXOFICLOUD_INTEGRATION=1 with MySQL and Redis to run integration tests.');
        }
        // No live calls to the breached-password API from tests (unit tests cover it).
        if (getenv('BREACHED_PASSWORD_CHECK') === false) {
            putenv('BREACHED_PASSWORD_CHECK=off');
        }
        // Fixed, test-only MFA keys (§6.13) unless the run provides its own.
        if (getenv('MFA_RECOVERY_KEY') === false) {
            putenv('MFA_SECRET_KEYS=t1:' . base64_encode(str_repeat("\x11", 32)));
            putenv('MFA_SECRET_ACTIVE_KEY=t1');
            putenv('MFA_RECOVERY_KEY=' . base64_encode(str_repeat("\x22", 32)));
        }
        // Fixed, test-only contact key (provisioning PV-390) unless the run provides its own.
        if (getenv('CONTACT_DATA_KEYS') === false) {
            putenv('CONTACT_DATA_KEYS=t1:' . base64_encode(str_repeat("\x33", 32)));
            putenv('CONTACT_DATA_ACTIVE_KEY=t1');
        }
    }

    protected static function env(string $key): string
    {
        $value = getenv($key);
        self::assertIsString($value, $key . ' must be set for integration tests');

        return $value;
    }

    protected static function pdo(): PDO
    {
        return new PDO(self::env('DB_DSN'), self::env('DB_USERNAME'), self::env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    protected static function resetDatabase(): void
    {
        $pdo = self::pdo();
        $pdo->exec('DROP TABLE IF EXISTS registration_failovers');
        $pdo->exec('DROP TABLE IF EXISTS order_line_privacy_changes');
        $pdo->exec('DROP TABLE IF EXISTS order_compensations');
        $pdo->exec('DROP TABLE IF EXISTS domain_privacy_changes');
        $pdo->exec('DROP TABLE IF EXISTS domain_auto_renew_runs');
        $pdo->exec('DROP TABLE IF EXISTS domain_auto_renew');
        $pdo->exec('DROP TABLE IF EXISTS domain_restore_requests');
        $pdo->exec('DROP TABLE IF EXISTS domain_expiry_reminders');
        $pdo->exec('DROP TABLE IF EXISTS domain_nameserver_changes');
        $pdo->exec('DROP TABLE IF EXISTS dns_record_flags');
        $pdo->exec('DROP TABLE IF EXISTS dns_zone_departures');
        $pdo->exec('DROP TABLE IF EXISTS dns_changes');
        $pdo->exec('DROP TABLE IF EXISTS dns_records');
        $pdo->exec('DROP TABLE IF EXISTS domain_abuse_holds');
        $pdo->exec('DROP TABLE IF EXISTS domain_registrant_contacts');
        $pdo->exec('DROP TABLE IF EXISTS domain_contact_changes');
        $pdo->exec('DROP TABLE IF EXISTS domain_verification_reminders');
        $pdo->exec('DROP TABLE IF EXISTS domain_registry_reads');
        $pdo->exec('DROP TABLE IF EXISTS domain_renewals');
        $pdo->exec('DROP TABLE IF EXISTS domain_transfers_in');
        $pdo->exec('DROP TABLE IF EXISTS domain_lock_requests');
        $pdo->exec('DROP TABLE IF EXISTS domain_transfers_out');
        // Migration 0051: a renewal line names its domain, and the domain names its registration line.
        $renewsKey = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'order_lines' AND CONSTRAINT_NAME = 'fk_order_lines_renews'");
        if ($renewsKey !== false && (int) $renewsKey->fetchColumn() > 0) {
            $pdo->exec('ALTER TABLE order_lines DROP FOREIGN KEY fk_order_lines_renews');
        }
        $pdo->exec('DROP TABLE IF EXISTS domain_claims');
        $pdo->exec('DROP TABLE IF EXISTS domain_shared_emails');
        $pdo->exec('DROP TABLE IF EXISTS existing_domain_email_checks');
        $pdo->exec('DROP TABLE IF EXISTS domain_assignments');
        $pdo->exec('DROP TABLE IF EXISTS registrar_domain_checks');
        $pdo->exec('DROP TABLE IF EXISTS registrar_renewals_seen');
        $pdo->exec('DROP TABLE IF EXISTS registrar_domains');
        $pdo->exec('DROP TABLE IF EXISTS domains');
        $pdo->exec('DROP TABLE IF EXISTS provisioning_job_events');
        $pdo->exec('DROP TABLE IF EXISTS provisioning_jobs');
        $pdo->exec('DROP TABLE IF EXISTS gateway_webhook_status');
        $pdo->exec('DROP TABLE IF EXISTS registrar_api_check_items');
        $pdo->exec('DROP TABLE IF EXISTS registrar_api_checks');
        $pdo->exec('DROP TABLE IF EXISTS seller_details');
        $pdo->exec('DROP TABLE IF EXISTS payment_fee_settings');
        $pdo->exec('DROP TABLE IF EXISTS credit_holds');
        $pdo->exec('DROP TABLE IF EXISTS external_refunds');
        $pdo->exec('DROP TABLE IF EXISTS external_refund_checks');
        $pdo->exec('DROP TABLE IF EXISTS credit_notes');
        $pdo->exec('DROP TABLE IF EXISTS hosting_plan_change_credits');
        $pdo->exec('DROP TABLE IF EXISTS refunds');
        $pdo->exec('DROP TABLE IF EXISTS gateway_events');
        $pdo->exec('DROP TABLE IF EXISTS payment_attempts');
        $pdo->exec('DROP TABLE IF EXISTS credit_topups');
        $pdo->exec('DROP TABLE IF EXISTS journal_lines');
        $pdo->exec('DROP TABLE IF EXISTS journal_entries');
        $pdo->exec('DROP TABLE IF EXISTS ledger_accounts');
        $pdo->exec('DROP TABLE IF EXISTS invoice_lines');
        $pdo->exec('DROP TABLE IF EXISTS invoices');
        $pdo->exec('DROP TABLE IF EXISTS registrar_domain_syncs');
        $pdo->exec('DROP TABLE IF EXISTS hosting_open_requests');
        $pdo->exec('DROP TABLE IF EXISTS hosting_simulated_accounts');
        $pdo->exec('DROP TABLE IF EXISTS hosting_service_readings');
        $pdo->exec('DROP TABLE IF EXISTS hosting_plan_changes');
        $pdo->exec('DROP TABLE IF EXISTS hosting_credit_renewal_runs');
        $pdo->exec('DROP TABLE IF EXISTS hosting_credit_renewals');
        $pdo->exec('DROP TABLE IF EXISTS hosting_extra_days');
        $pdo->exec('DROP TABLE IF EXISTS hosting_suspension_hold_services');
        $pdo->exec('DROP TABLE IF EXISTS hosting_suspension_holds');
        $pdo->exec('DROP TABLE IF EXISTS hosting_ending_notices');
        $pdo->exec('DROP TABLE IF EXISTS hosting_suspensions');
        $pdo->exec('DROP TABLE IF EXISTS hosting_deletions');
        $pdo->exec('DROP TABLE IF EXISTS hosting_closure_holds');
        $pdo->exec('DROP TABLE IF EXISTS hosting_closures');
        $pdo->exec('DROP TABLE IF EXISTS hosting_renewal_reminders');
        $pdo->exec('DROP TABLE IF EXISTS hosting_renewals');
        $pdo->exec('DROP TABLE IF EXISTS hosting_services');
        $pdo->exec('DROP TABLE IF EXISTS order_line_hosting');
        $pdo->exec('DROP TABLE IF EXISTS order_lines');
        $pdo->exec('DROP TABLE IF EXISTS orders');
        $pdo->exec('DROP TABLE IF EXISTS document_sequences');
        $pdo->exec('DROP TABLE IF EXISTS account_billing_details');
        $pdo->exec('DROP TABLE IF EXISTS tax_rates');
        $pdo->exec('DROP TABLE IF EXISTS domain_lookup_settings');
        $pdo->exec('DROP TABLE IF EXISTS domain_search_settings');
        $pdo->exec('DROP TABLE IF EXISTS domain_extension_settings');
        $pdo->exec('DROP TABLE IF EXISTS domain_pricing_settings');
        $pdo->exec('DROP TABLE IF EXISTS provider_sync_requests');
        $pdo->exec('DROP TABLE IF EXISTS staff_recovery_codes');
        $pdo->exec('DROP TABLE IF EXISTS staff_totp');
        $pdo->exec('DROP TABLE IF EXISTS staff_passkeys');
        $pdo->exec('DROP TABLE IF EXISTS staff_invitations');
        $pdo->exec('DROP TABLE IF EXISTS staff_notices');
        $pdo->exec('DROP TABLE IF EXISTS staff_role_assignments');
        $pdo->exec('DROP TABLE IF EXISTS staff_members');
        $pdo->exec('DROP TABLE IF EXISTS audit_event_context');
        $pdo->exec('DROP TABLE IF EXISTS audit_events');
        $pdo->exec('DROP TABLE IF EXISTS audit_chain_head');
        $pdo->exec('DROP TABLE IF EXISTS identity_devices');
        $pdo->exec('DROP TABLE IF EXISTS identity_recovery_codes');
        $pdo->exec('DROP TABLE IF EXISTS identity_totp');
        $pdo->exec('DROP TABLE IF EXISTS operating_switch_changes');
        $pdo->exec('DROP TABLE IF EXISTS operating_switches');
        $pdo->exec('DROP TABLE IF EXISTS mfa_resets');
        $pdo->exec('DROP TABLE IF EXISTS email_changes');
        $pdo->exec('DROP TABLE IF EXISTS email_change_requests');
        $pdo->exec('DROP TABLE IF EXISTS password_reset_tokens');
        $pdo->exec('DROP TABLE IF EXISTS email_verification_tokens');
        $pdo->exec('DROP TABLE IF EXISTS account_members');
        $pdo->exec('DROP TABLE IF EXISTS hosting_domain_proofs');
        $pdo->exec('DROP TABLE IF EXISTS customer_notices');
        $pdo->exec('DROP TABLE IF EXISTS accounts');
        $pdo->exec('DROP TABLE IF EXISTS identities');
        $pdo->exec('DROP TABLE IF EXISTS example_accounts');
        $pdo->exec('DROP TABLE IF EXISTS email_delivery_events');
        $pdo->exec('DROP TABLE IF EXISTS email_outbox');
        $pdo->exec('DROP TABLE IF EXISTS provider_credential_intake');
        $pdo->exec('DROP TABLE IF EXISTS provider_credentials');
        $pdo->exec('DROP TABLE IF EXISTS payment_gateway_credentials');
        $pdo->exec('DROP TABLE IF EXISTS payment_webhook_secrets');
        $pdo->exec('DROP TABLE IF EXISTS domain_cost_skipped');
        $pdo->exec('DROP TABLE IF EXISTS domain_cost_feed_fields');
        $pdo->exec('DROP TABLE IF EXISTS provider_sync_runs');
        $pdo->exec('DROP TABLE IF EXISTS domain_cost_items');
        $pdo->exec('DROP TABLE IF EXISTS domain_cost_snapshots');
        $pdo->exec('DROP TABLE IF EXISTS fx_rate_values');
        $pdo->exec('DROP TABLE IF EXISTS fx_rate_sets');
        $pdo->exec('DROP TABLE IF EXISTS hosting_server_packages');
        $pdo->exec('DROP TABLE IF EXISTS hosting_servers');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_option_prices');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_option_choices');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_plan_options');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_costs');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_prices');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_provider_mappings');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_plan_cycles');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_plans');
        $pdo->exec('DROP TABLE IF EXISTS catalogue_products');
        $pdo->exec('DROP TABLE IF EXISTS schema_migrations');
    }

    protected static function basePath(): string
    {
        return dirname(__DIR__, 2);
    }
}
