<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Database;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * What the runtime MySQL user may do, table by table (identity threat model
 * §6.22, D-14). Applied by the schema owner after every migration: everything
 * the runtime user holds on the schema is revoked, then granted again from
 * POLICY. A table missing from POLICY stops the release (deny by default).
 */
final readonly class RuntimeGrants
{
    private const array CRUD = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    /** @var array<string, list<string>> table => privileges; [] means no access */
    public const array POLICY = [
        'account_members' => self::CRUD,
        'accounts' => self::CRUD,
        // Billing details (commerce CD-21): saved in place, never deleted (invoices snapshot them).
        'account_billing_details' => ['SELECT', 'INSERT', 'UPDATE'],
        // Tax table (CD-22, CD-28): append-only; the admin editor adds rows, nothing is updated or deleted.
        'tax_rates' => ['SELECT', 'INSERT'],
        // Orders and invoices (CD-24): lines are written once; on the headers only the status may change.
        'document_sequences' => ['SELECT', 'INSERT', 'UPDATE'],
        'orders' => ['SELECT', 'INSERT', 'UPDATE (status, status_changed_at)'],
        'order_lines' => ['SELECT', 'INSERT'],
        // Staff switch of a line to WHOIS privacy (provisioning PV-108): written once, never edited.
        'order_line_privacy_changes' => ['SELECT', 'INSERT'],
        'invoices' => ['SELECT', 'INSERT', 'UPDATE (status, status_changed_at)'],
        'invoice_lines' => ['SELECT', 'INSERT'],
        // Gateway webhooks (PY-7): genuine events are written once, never edited or removed.
        'gateway_events' => ['SELECT', 'INSERT'],
        // Payment attempts (payments PY-5, PY-6, PY-9): amounts and references are written once; only state and settlement columns move.
        'payment_attempts' => ['SELECT', 'INSERT', 'UPDATE (state, checkout_url, failure_reason, claimed_at, state_changed_at, gateway_transaction_id, paid_minor, paid_currency, fee_minor, paid_at, checks, next_check_at)'],
        // Top-ups of account credit (payments TF-4): written once; their state is their payment attempt's.
        'credit_topups' => ['SELECT', 'INSERT'],
        // Bank transfer accounts (payments BT-4): one per account; what Paystack returned is added, and a failed request may be asked again. Never removed.
        'bank_transfer_accounts' => ['SELECT', 'INSERT', 'UPDATE (state, requested_by, customer_code, gateway_account_id, account_number, account_name, bank_name, failure_reason, tries, claimed_at, requested_at, issued_at, state_changed_at)'],
        // Transfers to check (payments BT-5 to BT-11): the reference is written once; only the state, the outcome and the check columns move.
        'bank_transfer_receipts' => ['SELECT', 'INSERT', 'UPDATE (state, reason, transfer_account_id, attempt_id, gateway_transaction_id, amount_minor, currency, checks, next_check_at, claimed_at, state_changed_at)'],
        // Manual bank credit (payments MC-2, MC-7): what staff entered is written once; only the decisions and their entries are added.
        'manual_credits' => ['SELECT', 'INSERT', 'UPDATE (state, decided_by, decided_at, decision_note, entry_id, reversal_reason, reversal_note, reversal_requested_by, reversal_requested_at, reversal_decided_by, reversal_decided_at, reversal_entry_id, state_changed_at)'],
        // Holds on an account's credit (payments TF-11): who placed one and why is written once; only the lifting is added.
        'credit_holds' => ['SELECT', 'INSERT', 'UPDATE (lifted_at, lifted_by, lift_note)'],
        // Payment processing fee settings (payments PY-20): one row per gateway and currency, changed in place and audited.
        // Seller details on invoices (PD-4, PD-10): one row; values change, the row is never removed.
        'seller_details' => ['SELECT', 'INSERT', 'UPDATE (legal_name, address, rc_number, tin, vat_number, email, updated_by, updated_at)'],
        'payment_fee_settings' => ['SELECT', 'INSERT', 'UPDATE (enabled, percent_bp, flat_minor, flat_waived_below_minor, cap_minor, updated_by, updated_at)'],
        // Refunds (payments PY-22 to PY-25): amount, destination and requester are written once; only the state and decision columns move.
        'refunds' => ['SELECT', 'INSERT', 'UPDATE (state, approved_by, approved_at, closed_by, closed_at, gateway_refund_id, submitted_at, checks, next_check_at, checks_ended_at, settle_answer, settle_by, settle_at, settled_by, payout_tries, failure_reason, completed_at, state_changed_at)'],
        // Credit notes (PY-24, INV-004): issued once, never changed or removed.
        'credit_notes' => ['SELECT', 'INSERT'],
        // Refunds made outside PaxofiCloud (payments §13): a check per payment; a sighting is written once, then only its status moves.
        'external_refund_checks' => ['SELECT', 'INSERT', 'UPDATE (due_at, checks, requested_at, alerted_at, last_checked_at, last_result, last_error)'],
        // Webhooks received per gateway (payments ER-9): one row per gateway, updated in place, never removed.
        'gateway_webhook_status' => ['SELECT', 'INSERT', 'UPDATE'],
        'external_refunds' => ['SELECT', 'INSERT', 'UPDATE (status, last_seen_at, refund_id, recorded_at)'],
        // Provisioning (PV-12): jobs change state columns only; the timeline is append-only.
        'provisioning_jobs' => ['SELECT', 'INSERT', 'UPDATE (state, attempts, uncertain, loss_approved, next_attempt_at, lease_token, lease_expires_at, last_code, provider_ref, state_changed_at)'],
        'provisioning_job_events' => ['SELECT', 'INSERT'],
        // `source` is here so a domain's row can be locked (ED-16); a check ties it to the order, so it can never change.
        'domains' => ['SELECT', 'INSERT', 'UPDATE (source)'],
        // Registrar failover (PV-318): each move of a paid registration to another registrar, written once, never edited.
        'registration_failovers' => ['SELECT', 'INSERT'],
        // Daily domain sync (PV-304): one row per domain, replaced by each read; never deleted, and the domain it names never changes.
        'domain_registry_reads' => ['SELECT', 'INSERT', 'UPDATE (read_at, code, registry_expiry, missing_since, gone_at, differs_expiry, differs_told_expiry, unknown_since, verification_read_at, verified, verified_at)'],
        // Registrant verification reminders (PV-330): written once per stage, never edited.
        'domain_verification_reminders' => ['SELECT', 'INSERT'],
        'domain_contact_changes' => ['SELECT', 'INSERT', 'UPDATE (state, attempts, next_attempt_at, lease_token, lease_expires_at, last_code, state_changed_at)'],
        'domain_registrant_contacts' => ['SELECT', 'INSERT'],
        // Abuse holds (PV-336 to PV-338): placed once; only the registrar-side record and the release move; never deleted.
        'domain_abuse_holds' => ['SELECT', 'INSERT', 'UPDATE (registrar_hold_by, registrar_hold_at, released_by, released_at, release_reason)'],
        // Confirmed renewals (provisioning PV-146): written once, never edited.
        'domain_renewals' => ['SELECT', 'INSERT'],
        // Transfers in (provisioning PV-261, PV-262, PV-266): the sealed code is written once and only ever cleared; the times move once each.
        'domain_transfers_in' => ['SELECT', 'INSERT', 'UPDATE (sealed_auth_code, code_purged_at, sent_at, completed_at)'],
        // Lock requests (PV-275): the kind and who asked are written once; only the job columns move.
        'domain_lock_requests' => ['SELECT', 'INSERT', 'UPDATE (state, attempts, next_attempt_at, lease_token, lease_expires_at, last_code, state_changed_at)'],
        // Transfers out (PV-281): the check time, the start and the departure only.
        'domain_transfers_out' => ['SELECT', 'INSERT', 'UPDATE (checked_at, started_at, left_at)'],
        // WHOIS privacy changes after registration (PV-116): who asked, what for and the consent are written once; only the job columns move.
        'domain_privacy_changes' => ['SELECT', 'INSERT', 'UPDATE (state, attempts, next_attempt_at, lease_token, lease_expires_at, last_code, state_changed_at)'],
        // Name server changes (PV-168): the host list and who asked are written once; only the job columns move.
        'domain_nameserver_changes' => ['SELECT', 'INSERT', 'UPDATE (state, attempts, next_attempt_at, lease_token, lease_expires_at, last_code, state_changed_at)'],
        // DNS records (domain management DM-14): the records we hold for each zone; the customer adds, changes and removes them.
        'dns_records' => ['SELECT', 'INSERT', 'UPDATE (name, type, ttl, content, updated_at)', 'DELETE'],
        // DNS changes (DM-1): which record set and who asked are written once; only the job columns move.
        'dns_changes' => ['SELECT', 'INSERT', 'UPDATE (state, attempts, next_attempt_at, lease_token, lease_expires_at, last_code, state_changed_at)'],
        // Domains registered elsewhere (PV-404): the name, who added it and its proof value are written once.
        'outside_domains' => ['SELECT', 'INSERT', 'UPDATE (check_requested_at, checked_at, last_code, verified_at, uses_ours, used_ours_at, ns_checked_at, suspended_at, suspended_by, suspend_reason, removed_at, removed_reason, zone_gone_at)'],
        // Dangling DNS (PV-348): a departure is found once; only the check, the outcome and the time it ended move.
        'dns_zone_departures' => ['SELECT', 'INSERT', 'UPDATE (checked_at, last_code, done_at, outcome)'],
        // Flagged records (PV-352): rewritten by the daily scan.
        'dns_record_flags' => ['SELECT', 'INSERT', 'DELETE'],
        // Domain expiry reminders (PV-221): one row per domain, expiry and stage, written once.
        'domain_expiry_reminders' => ['SELECT', 'INSERT'],
        // Restore requests (PV-230): one row per domain and expiry, written once.
        'domain_restore_requests' => ['SELECT', 'INSERT'],
        // Auto-renew (PV-235, PV-237): choices are insert-only; a run is claimed, then finished once.
        'domain_auto_renew' => ['SELECT', 'INSERT'],
        'domain_auto_renew_runs' => ['SELECT', 'INSERT', 'UPDATE'],
        // Automatic refunds of undelivered lines (PV-38): one row per order, written once.
        'order_compensations' => ['SELECT', 'INSERT'],
        // Ledger (payments PY-13, LED-002): append-only journal; the chart of accounts is fixed by migration.
        'ledger_accounts' => ['SELECT'],
        'journal_entries' => ['SELECT', 'INSERT'],
        'journal_lines' => ['SELECT', 'INSERT'],
        // Append-only: events can be written and read, never changed or removed (T-39).
        'audit_events' => ['SELECT', 'INSERT'],
        // The single head row only moves forward.
        'audit_chain_head' => ['SELECT', 'UPDATE'],
        // DELETE is the 180-day privacy purge (T-51); the event keeps its commitment.
        'audit_event_context' => ['SELECT', 'INSERT', 'DELETE'],
        // Catalogue (commerce threat model CD-4, CD-5). Dated price and cost rows
        // are append-only: a change is a new row from a future date (PRC-005).
        'catalogue_costs' => ['SELECT', 'INSERT'],
        'catalogue_option_choices' => self::CRUD,
        'catalogue_option_prices' => ['SELECT', 'INSERT'],
        'catalogue_plan_cycles' => self::CRUD,
        'catalogue_plan_options' => self::CRUD,
        'catalogue_plans' => self::CRUD,
        'catalogue_prices' => ['SELECT', 'INSERT'],
        'catalogue_products' => self::CRUD,
        // Domains found at the registrars (THREAT-MODEL-EXISTING-DOMAINS.md ED-3): never deleted; which domain a row is never changes.
        'registrar_domains' => ['SELECT', 'INSERT', 'UPDATE (active, registered_at, expires_at, owner_hint, owner_read_at, owner_due_at, last_seen_at, missing_since, gone_at, hidden_at, hidden_by, linked_domain_id, owner_hash, owner_key, match_due_at, renews_itself, renewal_off_by, renewal_off_after, renewal_off_code)'],
        'registrar_renewals_seen' => ['SELECT', 'INSERT', 'UPDATE (id, state, closed_at, closed_by)'],
        'existing_domain_email_checks' => ['SELECT', 'INSERT', 'UPDATE'],
        // ED-9: an entry is added or removed, never edited.
        'domain_shared_emails' => ['SELECT', 'INSERT', 'DELETE'],
        // ED-10: whose claim it is and for which name never changes; forgotten after 30 days.
        'domain_claims' => ['SELECT', 'INSERT', 'DELETE', 'UPDATE (state, registrar_domain_id, owner_hash, code_hash, sent_at, tries, attempts, next_attempt_at, last_code, finished_at)'],
        // ED-11: what was proposed, for whom, by whom and why never changes.
        'domain_assignments' => ['SELECT', 'INSERT', 'UPDATE (domain_id, state, decided_by, decided_at, attempts, next_attempt_at, last_code, finished_at)'],
        'registrar_domain_checks' => ['SELECT', 'INSERT', 'UPDATE (requested_by, requested_at, checked_at, result)'],
        'registrar_domain_syncs' => ['SELECT', 'INSERT', 'UPDATE'],
        // Hosting servers (THREAT-MODEL-HOSTING.md HO-2): never deleted, and the host name never changes; packages are replaced by each reading.
        'hosting_servers' => ['SELECT', 'INSERT', 'UPDATE (name, state, max_accounts, max_disk_percent, disk_gb, read_at, accounts, disk_percent, tried_at, last_code, updated_at, updated_by)'],
        'hosting_server_packages' => ['SELECT', 'INSERT', 'DELETE'],
        // HO-7: what was sold is never edited. HO-8: a proof's value and domain never change.
        'order_line_hosting' => ['SELECT', 'INSERT'],
        'hosting_domain_proofs' => ['SELECT', 'INSERT', 'UPDATE (check_requested_at, checked_at, last_code, verified_at)'],
        // HO-3, HO-31: where an account lives, its user name and what was sold never change after it is written; services are never deleted.
        'hosting_services' => ['SELECT', 'INSERT', 'UPDATE (state, activated_at, paid_until, state_changed_at, plan_id, plan_name, package, term_started_at, term_price_minor, currency, renew, sync_at, sync_tries, sync_code, removed_at)'],
        // Changes of plan (HO-40 to HO-43): what was asked and what it gives back are never edited, only how far it is.
        // Renewals (HO-44 to HO-49, HO-57): the service and term are written once; reminders are never edited.
        'hosting_renewals' => ['SELECT', 'INSERT', 'UPDATE (state, order_id, line_no, price_minor, booked_at, term_end, prior_started_at, prior_price_minor)'],
        'hosting_renewal_reminders' => ['SELECT', 'INSERT'],
        // HO-53: a reason is closed, never removed.
        'hosting_suspensions' => ['SELECT', 'INSERT', 'UPDATE (suspended_at, closed_at, close_code, closed_by, close_note)'],
        // HO-72: extra time is given once and never edited. HO-46: choices are insert-only.
        'hosting_extra_days' => ['SELECT', 'INSERT'],
        'hosting_credit_renewals' => ['SELECT', 'INSERT'],
        'hosting_credit_renewal_runs' => ['SELECT', 'INSERT', 'UPDATE (outcome, finished_at)'],
        // HO-82 to HO-85: when it ended is written once; the days it is kept only grow.
        'hosting_closures' => ['SELECT', 'INSERT', 'UPDATE (kept_until, noticed_at, comeback_renewal_id, closed_at, close_code, backup_on, backup_read_at)'],
        // HO-83: an approval names who and when for good; only its state moves.
        'hosting_deletions' => ['SELECT', 'INSERT', 'UPDATE (state, state_changed_at, code, sent_at, backup_on)'],
        'hosting_closure_holds' => ['SELECT', 'INSERT', 'UPDATE (lifted_at, lifted_by, lift_note)'],
        'hosting_ending_notices' => ['SELECT', 'INSERT'],
        // HO-51: the list of a day never changes; it is only released.
        'hosting_suspension_holds' => ['SELECT', 'INSERT', 'UPDATE (released_at, released_by)'],
        'hosting_suspension_hold_services' => ['SELECT', 'INSERT'],
        'hosting_plan_changes' => ['SELECT', 'INSERT', 'UPDATE (state, code, order_id, line_no, term_price_minor, next_at, tries, finished_at)'],
        'hosting_plan_change_credits' => ['SELECT', 'INSERT', 'UPDATE (result, refund_id)'],
        // HO-36: one row per service, overwritten by each reading.
        // HO-91: removed with the account.
        'hosting_service_readings' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        // HO-16: a request goes when it is read or after a few minutes.
        'hosting_open_requests' => ['SELECT', 'INSERT', 'UPDATE (answered_at, code, sealed_link)', 'DELETE'],
        // HO-6: test sites only; empty in production.
        'hosting_simulated_accounts' => ['SELECT', 'INSERT', 'UPDATE (package, suspend_reason)', 'DELETE'],
        'catalogue_provider_mappings' => self::CRUD,
        'email_outbox' => self::CRUD,
        // Support tickets (THREAT-MODEL-SUPPORT.md SU-12, SU-13): only the state moves; messages and notes are written once and go with their ticket.
        'support_tickets' => ['SELECT', 'INSERT', 'UPDATE (department, priority, status, assigned_to, last_message_at, answer_due_at, first_answered_at, alerted_at, closed_at, closed_by)', 'DELETE'],
        'support_messages' => ['SELECT', 'INSERT'],
        'support_notes' => ['SELECT', 'INSERT'],
        'support_saved_replies' => self::CRUD,
        // Abuse reports (THREAT-MODEL-ABUSE-REPORTS.md AB-14, AB-15): what was reported is written once.
        'abuse_reports' => ['SELECT', 'INSERT', 'UPDATE (state, taken_by, taken_at, alerted_at, closed_by, closed_at, result, note)', 'DELETE'],
        // THREAT-MODEL-RECONCILIATION.md RC-12: what differed is never deleted, and a note is written once.
        'reconciliation_sources' => self::CRUD,
        'reconciliation_differences' => ['SELECT', 'INSERT', 'UPDATE (label, ours, theirs, critical, state, first_seen_at, last_seen_at, state_changed_at, changed_by, told_at)'],
        'reconciliation_notes' => ['SELECT', 'INSERT'],
        // THREAT-MODEL-NOTIFICATIONS.md NB-5, NB-8: only whether it was read changes; old ones are deleted.
        'customer_notices' => ['SELECT', 'INSERT', 'UPDATE (read_at)', 'DELETE'],
        'staff_notices' => ['SELECT', 'INSERT', 'UPDATE (read_at)', 'DELETE'],
        // Delivery reports (email E-15): written once by the web tier's webhook receivers, never edited; rows go with their outbox row.
        'email_delivery_events' => ['SELECT', 'INSERT'],
        // Exchange rates (CD-16): a held set is never edited; confirmations are new sets.
        'fx_rate_sets' => ['SELECT', 'INSERT'],
        'fx_rate_values' => ['SELECT', 'INSERT'],
        // Domain cost snapshots and sync runs (CD-13, DR-8): written once, never edited.
        'domain_cost_snapshots' => ['SELECT', 'INSERT'],
        'domain_cost_items' => ['SELECT', 'INSERT'],
        'domain_cost_skipped' => ['SELECT', 'INSERT'],
        'domain_cost_feed_fields' => ['SELECT', 'INSERT'],
        'provider_sync_runs' => ['SELECT', 'INSERT'],
        // Domain pricing settings and per-extension settings (DX-5, DX-9, DX-10): edited in place, every change audited.
        'domain_pricing_settings' => ['SELECT', 'INSERT', 'UPDATE'],
        'domain_extension_settings' => ['SELECT', 'INSERT', 'UPDATE'],
        // Domain search and per-extension lookup settings (DS-21 to DS-23): edited in place, every change audited.
        'domain_search_settings' => ['SELECT', 'INSERT', 'UPDATE'],
        'domain_lookup_settings' => ['SELECT', 'INSERT', 'UPDATE'],
        // Registrar API checks (GO-10): shapes only, written once, never edited.
        'registrar_api_checks' => ['SELECT', 'INSERT'],
        'registrar_api_check_items' => ['SELECT', 'INSERT'],
        // "Sync now" requests (DR-12): UPDATE only so the provider worker can mark a claim.
        'provider_sync_requests' => ['SELECT', 'INSERT', 'UPDATE'],
        'email_verification_tokens' => self::CRUD,
        'password_reset_tokens' => self::CRUD,
        // Email change links and completed changes (THREAT-MODEL-IDENTITY §6.34).
        'email_change_requests' => self::CRUD,
        'email_changes' => self::CRUD,
        'mfa_resets' => self::CRUD,
        // Operating switches (OS-10): the current state moves in place, never removed; the history is append-only apart from its decision.
        // HO-94: an entry is added or removed, never edited.
        'hosting_test_customers' => ['SELECT', 'INSERT', 'DELETE'],
        'operating_switches' => ['SELECT', 'INSERT', 'UPDATE (is_on, order_level, changed_at, changed_by, change_id)'],
        'operating_switch_changes' => ['SELECT', 'INSERT', 'UPDATE (state, decided_by, decided_at)'],
        'identities' => self::CRUD,
        'identity_devices' => self::CRUD,
        'identity_recovery_codes' => self::CRUD,
        'identity_totp' => self::CRUD,
        // Sealed boxes waiting for the provider worker (PC-5): replaced by delete + insert, never edited.
        'provider_credential_intake' => ['SELECT', 'INSERT', 'DELETE'],
        'provider_credentials' => self::CRUD,
        // PY-3: gateway keys, encrypted under the payments key ring; written once and re-encrypted, never deleted by the app.
        'payment_gateway_credentials' => ['SELECT', 'INSERT', 'UPDATE'],
        // WK-1: copies of the webhook secrets, rewritten by the payments worker, never deleted.
        'payment_webhook_secrets' => ['SELECT', 'INSERT', 'UPDATE'],
        // Migration bookkeeping belongs to the owner alone.
        'schema_migrations' => [],
        'staff_invitations' => self::CRUD,
        'staff_members' => self::CRUD,
        'staff_passkeys' => self::CRUD,
        'staff_recovery_codes' => self::CRUD,
        'staff_role_assignments' => self::CRUD,
        'staff_totp' => self::CRUD,
    ];

    private const string IDENTIFIER = '/^[a-z0-9_]{1,64}$/';

    public function __construct(private Connection $connection, private Repository $repository)
    {
    }

    /**
     * With $olderRelease (deploy pipeline threat model §12, RB-2) a table this
     * release does not know, added by the newer one, is not a reason to refuse:
     * it gets no access at all.
     *
     * @return array{tables: int, granted: int}
     * @throws GrantsRefused
     */
    public function apply(string $runtimeUser, bool $olderRelease = false): array
    {
        if (preg_match(self::IDENTIFIER, $runtimeUser) !== 1) {
            throw new GrantsRefused('runtime user name must match ' . self::IDENTIFIER);
        }
        $schema = Row::string($this->repository->fetchAll('SELECT DATABASE() AS name')[0] ?? [], 'name');
        if (preg_match(self::IDENTIFIER, $schema) !== 1) {
            throw new GrantsRefused('no valid schema selected');
        }
        $tables = array_map(
            static fn (array $row): string => Row::string($row, 'name'),
            $this->repository->fetchAll(
                "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = :schema AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME",
                ['schema' => $schema],
            ),
        );
        $unknown = array_values(array_diff($tables, array_keys(self::POLICY)));
        if ($unknown !== [] && !$olderRelease) {
            throw new GrantsRefused('tables without a runtime grant policy: ' . implode(', ', array_map(self::safe(...), $unknown)));
        }

        $user = "'" . $runtimeUser . "'@'%'";
        $granted = 0;
        // Reset first, within the owner's own schema (the owner has no global privileges).
        $statements = [];
        foreach (array_merge(['*'], $tables) as $table) {
            $level = '`' . $schema . '`.' . ($table === '*' ? '*' : '`' . self::identifier($table) . '`');
            $statements[] = 'REVOKE IF EXISTS ALL PRIVILEGES ON ' . $level . ' FROM ' . $user . ' IGNORE UNKNOWN USER';
            $statements[] = 'REVOKE IF EXISTS GRANT OPTION ON ' . $level . ' FROM ' . $user . ' IGNORE UNKNOWN USER';
        }
        foreach ($tables as $table) {
            $privileges = self::POLICY[$table] ?? [];
            if ($privileges === []) {
                continue;
            }
            $statements[] = 'GRANT ' . implode(', ', $privileges) . ' ON `' . $schema . '`.`' . $table . '` TO ' . $user;
            $granted++;
        }
        foreach ($statements as $statement) {
            // Identifiers are validated above and privileges are constants (§6.22).
            $this->connection->execute($statement);
        }

        return ['tables' => count($tables), 'granted' => $granted];
    }

    private static function identifier(string $name): string
    {
        if (preg_match(self::IDENTIFIER, $name) !== 1) {
            throw new GrantsRefused('unexpected table name');
        }

        return $name;
    }

    private static function safe(string $name): string
    {
        return preg_match(self::IDENTIFIER, $name) === 1 ? $name : '(invalid name)';
    }
}
