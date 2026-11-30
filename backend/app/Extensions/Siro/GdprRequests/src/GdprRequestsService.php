<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GdprRequests;

use App\Models\Address;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\ProductReview;
use App\Models\Subscription;
use App\Models\Wishlist;
use App\Modules\Extension\Application\ExtensionScope;
use App\Modules\Mail\Application\MailTemplateRegistry;
use App\Modules\Platform\Infrastructure\CustomerPrivacyService;
use App\Support\Arr;
use App\Support\CommerceScope;
use Siro\Core\Env;
use App\Support\Ids;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Schema;

/**
 * Free GDPR Data Requests (siro/gdpr-requests).
 *
 * The request workflow + admin review + extended entity coverage around
 * core's synchronous privacy primitives. Export/erasure execution calls
 * `CustomerPrivacyService::export/anonymize` — never re-implements them.
 * Core tables are written ONLY through core services or the owning model;
 * this service never issues raw SQL against a core table except the
 * read-only SELECTs and the §4 delete/anonymise actions on extension
 * tables and the owning models listed in SPEC §9.2.
 *
 * State machine (SPEC §3.2): received → identity_pending (guests only,
 * SLA clock paused) → under_review → approved → fulfilling → fulfilled →
 * closed, plus rejected / cancelled / blocked / expired. The erasure
 * dry-run preview is a hard constraint: fulfilment refuses to run until a
 * dry-run audit event exists whose preview counts still match a fresh
 * computation.
 *
 * Guest identity is email-only: the plaintext address is held in
 * `guest_email_pending` ONLY while `identity_pending` (resend path) and
 * is cleared on verification, expiry or cancellation.
 */
final class GdprRequestsService
{
    public const EXTENSION_ID = 'siro/gdpr-requests';

    public const SCOPE_STORE_ID = 'default';
    public const SCOPE_CHANNEL_ID = 'web';

    public const DEFAULT_SLA_DAYS = 30;
    public const MIN_SLA_DAYS = 15;
    public const MAX_SLA_DAYS = 30;
    public const DEFAULT_VERIFY_EXPIRY_DAYS = 7;
    public const MIN_VERIFY_EXPIRY_DAYS = 1;
    public const MAX_VERIFY_EXPIRY_DAYS = 14;
    public const DEFAULT_EXPORT_DOWNLOAD_DAYS = 7;
    public const MIN_EXPORT_DOWNLOAD_DAYS = 1;
    public const MAX_EXPORT_DOWNLOAD_DAYS = 14;
    public const DEFAULT_REQUEST_RETENTION_MONTHS = 24;
    public const MIN_REQUEST_RETENTION_MONTHS = 12;
    public const MAX_REQUEST_RETENTION_MONTHS = 36;

    public const MAX_RESENDS = 3;
    public const MIN_RESEND_SECONDS = 60;
    public const AUTO_CLOSE_DAYS = 7;
    public const DUE_SOON_DAYS = 7;

    public const EVENT_DUE = 'gdpr-requests.due';
    public const EVENT_RECEIVED = 'gdpr-requests.received';
    public const EVENT_VERIFY = 'gdpr-requests.verify';
    public const EVENT_EXPORT_READY = 'gdpr-requests.export-ready';
    public const EVENT_CLOSED = 'gdpr-requests.closed';

    /** @var list<string> States in which a request still counts as open. */
    public const OPEN_STATES = ['received', 'identity_pending', 'under_review', 'approved', 'fulfilling', 'blocked'];

    /** @var list<string> Terminal states (no further transition). */
    public const TERMINAL_STATES = ['closed', 'rejected', 'cancelled', 'expired'];

    /** @var list<string> Request types. */
    public const TYPES = ['export', 'erasure', 'rectification'];

    /**
     * @var array<string, list<string>> Action → states it may run from.
     */
    private const TRANSITIONS = [
        'approve' => ['received', 'under_review'],
        'reject' => ['received', 'under_review', 'approved'],
        'block' => ['received', 'under_review', 'approved'],
        'fulfil' => ['approved', 'blocked'],
        'close' => ['fulfilled'],
        'cancel' => ['received', 'identity_pending', 'under_review', 'approved'],
        'confirm' => ['fulfilled'],
    ];

    public function __construct(
        private readonly ?CustomerPrivacyService $privacy = null,
        private readonly ?string $exportDir = null,
    ) {
    }

    // ------------------------------------------------------------ URL helpers

    public static function storefrontBaseUrl(): string
    {
        $url = trim((string) (Env::get('STOREFRONT_URL', '') !== '' ? Env::get('STOREFRONT_URL', '') : Env::get('APP_URL', 'https://ecommerce.sirophp.com')));
        return rtrim($url, '/') ?: 'https://ecommerce.sirophp.com';
    }

    public static function apiBaseUrl(): string
    {
        $url = trim((string) Env::get('APP_URL', 'https://ecommerce.sirophp.com'));
        return rtrim($url, '/') ?: 'https://ecommerce.sirophp.com';
    }

    /** @return array{store_id: string, channel_id: string} */
    public static function defaultScope(): array
    {
        return ['store_id' => self::SCOPE_STORE_ID, 'channel_id' => self::SCOPE_CHANNEL_ID];
    }

    // ------------------------------------------------------------- submission

    /**
     * Signed-in submission. Session auth IS the verification (SPEC §3.4).
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    public function submitSignedIn(CommerceScope $scope, string $customerId, string $type, array $details = []): array
    {
        if (!in_array($type, self::TYPES, true)) throw new \InvalidArgumentException('Unknown request type');
        // get() (fetch-all) rather than find()/first(): core Database::first()
        // leaves the statement cursor open, which blocks later DDL on
        // SQLite (Review Requests PLATFORM-BUG-1).
        $customers = Customer::query()->where('id', $customerId)->get();
        $customer = $customers[0] ?? null;
        if ($customer === null) throw new \RuntimeException('Customer not found');
        $settings = $this->settingsForScope($scope);
        if ($settings['enabled'] === false) throw new \RuntimeException('GDPR requests are disabled');
        $scopeRow = ExtensionScope::fromScope($scope);
        $existing = $this->openRequestForCustomer($scopeRow, $customerId, $type);
        if ($existing !== null) {
            throw new DuplicateRequestException('An open ' . $type . ' request already exists: ' . Arr::str($existing, 'id'));
        }
        $details = $this->validateDetails($type, $details, $customerId);
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        $dueAt = date('Y-m-d H:i:s', time() + $settings['sla_days'] * 86400);
        Database::table('ext_gdpr_requests')->insert([
            'id' => $id,
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'type' => $type,
            'state' => 'received',
            'customer_id' => $customerId,
            'guest_email_hash' => null,
            'guest_email_pending' => null,
            'guest_order_id' => null,
            'verify_token_hash' => null,
            'verify_expires_at' => null,
            'details_json' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
            'sla_due_at' => $dueAt,
            'sla_paused_seconds' => 0,
            'download_token_hash' => null,
            'download_expires_at' => null,
            'blocked_reason' => null,
            'rejection_reason' => null,
            'core_privacy_request_id' => null,
            'fulfilled_at' => null,
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->auditEvent($scopeRow, $id, 'shopper', null, 'received', 'Request submitted (' . $type . ')');
        $row = $this->findRequest($id);
        if ($row === null) throw new \RuntimeException('Request could not be created');
        $customerRow = Arr::row($customer);
        $this->notify(self::EVENT_RECEIVED, Arr::str($customerRow, 'email'), [
            'customer_name' => Arr::str($customerRow, 'name', 'Customer'),
            'request_type' => $type,
            'request_id' => $id,
            'due_date' => $dueAt,
            'manage_url' => self::storefrontBaseUrl() . '/account',
        ], $scopeRow, $id);
        return $this->presentRequest($row);
    }

    /**
     * Guest submission: order number + the email on that order. The request
     * sits in `identity_pending` with the SLA clock paused until the
     * verification link is clicked (SPEC §3.4).
     * @return array<string, mixed>
     */
    public function submitGuest(CommerceScope $scope, string $orderNumber, string $email, string $type): array
    {
        if (!in_array($type, ['export', 'erasure'], true)) throw new \InvalidArgumentException('Guests may only request export or erasure');
        $email = strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('A valid email is required');
        $orderNumber = trim($orderNumber);
        if ($orderNumber === '') throw new \InvalidArgumentException('An order number is required');
        $settings = $this->settingsForScope($scope);
        if ($settings['enabled'] === false) throw new \RuntimeException('GDPR requests are disabled');
        $scopeRow = ExtensionScope::fromScope($scope);
        $order = $this->firstRow(
            'SELECT * FROM orders WHERE number = ? AND store_id = ? AND channel_id = ?',
            [$orderNumber, $scopeRow['store_id'], $scopeRow['channel_id']]
        );
        // Do not disclose whether the order exists or the email mismatches:
        // both failures look identical to the caller.
        if ($order === null) throw new \InvalidArgumentException('No order matches that number and email');
        $orderEmail = strtolower(trim(Arr::str($order, 'guest_email')));
        $orderCustomerId = Arr::str($order, 'customer_id');
        if ($orderCustomerId !== '') {
            // The order belongs to a registered customer: the requester must
            // sign in (SPEC §3.4). The guest path never serves it.
            throw new \InvalidArgumentException('This order belongs to a registered account — please sign in to request');
        }
        if ($orderEmail === '' || !hash_equals($orderEmail, $email)) {
            throw new \InvalidArgumentException('No order matches that number and email');
        }
        $emailHash = hash('sha256', $email);
        $existing = $this->openRequestForGuest($scopeRow, $emailHash, $type);
        if ($existing !== null) {
            throw new DuplicateRequestException('An open ' . $type . ' request already exists: ' . Arr::str($existing, 'id'));
        }
        $now = date('Y-m-d H:i:s');
        $id = Ids::new();
        // The verification token is derived, not random: the spec requires
        // a resend to reuse the SAME token, but the token is stored only
        // as a SHA-256 hash — a random token could never be recovered for
        // the resend. HMAC(request id, server secret) is 32 bytes,
        // unguessable without the secret (and the request id itself is a
        // 26-char random value), single-use (hash cleared on first use)
        // and expiry-bound. See verifyToken().
        $token = $this->verifyToken($id);
        $verifyExpiresAt = date('Y-m-d H:i:s', time() + $settings['verify_expiry_days'] * 86400);
        $dueAt = date('Y-m-d H:i:s', time() + $settings['sla_days'] * 86400);
        Database::table('ext_gdpr_requests')->insert([
            'id' => $id,
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
            'type' => $type,
            'state' => 'identity_pending',
            'customer_id' => null,
            'guest_email_hash' => $emailHash,
            'guest_email_pending' => $email,
            'guest_order_id' => Arr::str($order, 'id'),
            'verify_token_hash' => hash('sha256', $token),
            'verify_expires_at' => $verifyExpiresAt,
            'details_json' => null,
            'sla_due_at' => $dueAt,
            'sla_paused_seconds' => 0,
            'download_token_hash' => null,
            'download_expires_at' => null,
            'blocked_reason' => null,
            'rejection_reason' => null,
            'core_privacy_request_id' => null,
            'fulfilled_at' => null,
            'closed_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->auditEvent($scopeRow, $id, 'guest', null, 'identity_pending', 'Guest request submitted (' . $type . '), verification pending');
        $this->notify(self::EVENT_VERIFY, $email, [
            'customer_name' => 'Guest buyer',
            'verify_url' => self::apiBaseUrl() . '/api/ext/siro/gdpr-requests/public/verify?request_id=' . urlencode($id) . '&token=' . urlencode($token),
            'expires_at' => $verifyExpiresAt,
        ], $scopeRow, $id);
        $row = $this->findRequest($id);
        if ($row === null) throw new \RuntimeException('Request could not be created');
        return $this->presentRequest($row);
    }

    /**
     * Validate rectification details. Field picker over customer name /
     * email / phone and address fields (SPEC §3.1); export/erasure take an
     * optional free-text note only.
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function validateDetails(string $type, array $details, string $customerId): array
    {
        if ($type !== 'rectification') {
            $note = Arr::str($details, 'note');
            return $note === '' ? [] : ['note' => $note];
        }
        $field = Arr::str($details, 'field');
        $value = Arr::str($details, 'value');
        $allowed = ['name', 'email', 'phone', 'address.label', 'address.line1', 'address.city', 'address.phone'];
        if (!in_array($field, $allowed, true)) throw new \InvalidArgumentException('Rectification field must be one of: ' . implode(', ', $allowed));
        if ($value === '') throw new \InvalidArgumentException('A corrected value is required');
        if ($field === 'email' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) throw new \InvalidArgumentException('The corrected email is not valid');
        $out = ['field' => $field, 'value' => $value];
        if (str_starts_with($field, 'address.')) {
            $addressId = Arr::str($details, 'address_id');
            if ($addressId === '') throw new \InvalidArgumentException('An address is required for address corrections');
            $addresses = Address::query()->where('id', $addressId)->get();
            $address = $addresses[0] ?? null;
            if ($address === null || Arr::str(Arr::row($address), 'customer_id') !== $customerId) {
                throw new \InvalidArgumentException('The address does not belong to this customer');
            }
            $out['address_id'] = $addressId;
        }
        return $out;
    }

    // ------------------------------------------------------------ guest flow

    /**
     * Click the single-use verification link: identity_pending →
     * under_review, SLA clock resumes (due date moves by the paused time),
     * plaintext guest email + token hash cleared (SPEC §3.4).
     * @return array<string, mixed>|null Null when the link is unknown.
     */
    public function verifyGuest(string $requestId, string $token): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        if (Arr::str($row, 'state') !== 'identity_pending') return null;
        $storedHash = Arr::str($row, 'verify_token_hash');
        if ($storedHash === '' || !hash_equals($storedHash, hash('sha256', $token))) return null;
        $expiresAt = Arr::str($row, 'verify_expires_at');
        if ($expiresAt !== '' && strtotime($expiresAt) !== false && strtotime($expiresAt) <= time()) return null;
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $createdAt = strtotime(Arr::str($row, 'created_at'));
        $paused = $createdAt === false ? 0 : max(0, time() - $createdAt);
        $dueAt = Arr::str($row, 'sla_due_at');
        $dueTs = strtotime($dueAt);
        $newDueAt = $dueTs === false ? $dueAt : date('Y-m-d H:i:s', $dueTs + $paused);
        $now = date('Y-m-d H:i:s');
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, verify_token_hash = NULL, guest_email_pending = NULL, sla_paused_seconds = ?, sla_due_at = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['under_review', $paused, $newDueAt, $now, $requestId, 'identity_pending']
        );
        $this->auditEvent($scopeRow, $requestId, 'guest', 'identity_pending', 'under_review', 'Guest identity verified; SLA clock resumed (paused ' . $paused . 's)');
        $updated = $this->findRequest($requestId);
        if ($updated === null) return null;
        $email = $this->guestEmailFor($updated);
        if ($email !== '') {
            $this->notify(self::EVENT_RECEIVED, $email, [
                'customer_name' => 'Guest buyer',
                'request_type' => Arr::str($updated, 'type'),
                'request_id' => $requestId,
                'due_date' => $newDueAt,
                'manage_url' => '',
            ], $scopeRow, $requestId);
        }
        return $this->presentRequest($updated);
    }

    /**
     * Resend the verification email (SPEC §3.4, RV-09): reuses the existing
     * token and expiry, max 3 resends per request, at least 60s apart.
     * @return array{ok: bool, error?: string, http?: int}
     */
    public function resendVerify(string $requestId, string $email): array
    {
        $email = strtolower(trim($email));
        $row = $this->findRequest($requestId);
        if ($row === null || Arr::str($row, 'state') !== 'identity_pending') {
            return ['ok' => false, 'error' => 'No pending verification for this request', 'http' => 422];
        }
        if (!hash_equals(Arr::str($row, 'guest_email_hash'), hash('sha256', $email))) {
            return ['ok' => false, 'error' => 'No pending verification for this request', 'http' => 422];
        }
        $expiresAt = Arr::str($row, 'verify_expires_at');
        if ($expiresAt !== '' && strtotime($expiresAt) !== false && strtotime($expiresAt) <= time()) {
            return ['ok' => false, 'error' => 'The verification link has expired — please submit a new request', 'http' => 422];
        }
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $resends = $this->resendEvents($requestId);
        if (count($resends) >= self::MAX_RESENDS) {
            return ['ok' => false, 'error' => 'Verification email resend limit reached', 'http' => 429];
        }
        $last = $resends[0] ?? null;
        if ($last !== null) {
            $lastAt = strtotime(Arr::str($last, 'created_at'));
            if ($lastAt !== false && time() - $lastAt < self::MIN_RESEND_SECONDS) {
                return ['ok' => false, 'error' => 'Please wait before requesting another verification email', 'http' => 429];
            }
        }
        // The resend reuses the existing token and expiry (SPEC §3.4):
        // verifyToken() derives the same token from the request id, so the
        // re-sent link is identical to the first one and the old copy
        // stays valid — the token is single-use and unexpired, so a second
        // copy of the same link is harmless.
        $token = $this->verifyToken($requestId);
        $this->auditEvent($scopeRow, $requestId, 'guest', 'identity_pending', 'identity_pending', 'Verification email resent (resend ' . (count($resends) + 1) . ' of ' . self::MAX_RESENDS . ')');
        $sent = $this->notify(self::EVENT_VERIFY, $email, [
            'customer_name' => 'Guest buyer',
            'verify_url' => self::apiBaseUrl() . '/api/ext/siro/gdpr-requests/public/verify?request_id=' . urlencode($requestId) . '&token=' . urlencode($token),
            'expires_at' => $expiresAt,
        ], $scopeRow, $requestId);
        if (!$sent) return ['ok' => false, 'error' => 'Verification email could not be sent', 'http' => 422];
        return ['ok' => true];
    }

    /**
     * Guest cancel via the link in any request email (email must match).
     * @return array<string, mixed>|null
     */
    public function cancelGuest(string $requestId, string $email): ?array
    {
        $email = strtolower(trim($email));
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        if (!hash_equals(Arr::str($row, 'guest_email_hash'), hash('sha256', $email))) return null;
        return $this->cancelRequest($row, 'guest');
    }

    // ---------------------------------------------------------- shopper flow

    /**
     * My-account request list (signed-in). Newest first.
     * @return list<array<string, mixed>>
     */
    public function listForCustomer(CommerceScope $scope, string $customerId): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $rows = Database::select(
            'SELECT * FROM ext_gdpr_requests WHERE store_id = ? AND channel_id = ? AND customer_id = ? ORDER BY created_at DESC LIMIT 50',
            [$scopeRow['store_id'], $scopeRow['channel_id'], $customerId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->presentRequest($row);
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    public function cancelSignedIn(string $requestId, string $customerId): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null || Arr::str($row, 'customer_id') !== $customerId) return null;
        return $this->cancelRequest($row, 'shopper');
    }

    /** @return array<string, mixed>|null Null only when the request does not
     * exist or belongs to another customer. An existing own request in a
     * non-confirmable state throws (SPEC §11.1: illegal transitions
     * are 422, not 404). */
    public function confirmSignedIn(string $requestId, string $customerId): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null || Arr::str($row, 'customer_id') !== $customerId) return null;
        $confirmed = $this->transitionRequest($row, 'confirm', 'shopper', null, 'fulfilled', 'closed');
        if ($confirmed === null) {
            throw new \InvalidArgumentException('Request cannot be confirmed in state ' . Arr::str($row, 'state'));
        }
        return $confirmed;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null Null only when the request does not
     * exist (or belongs to another requester). An existing request in a
     * state that cannot be cancelled throws (SPEC §11.1: illegal
     * transitions are 422, not 404).
     */
    private function cancelRequest(array $row, string $actor): ?array
    {
        $from = Arr::str($row, 'state');
        if (!in_array($from, self::TRANSITIONS['cancel'], true)) {
            throw new \InvalidArgumentException('Request cannot be cancelled in state ' . $from);
        }
        $id = Arr::str($row, 'id');
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $now = date('Y-m-d H:i:s');
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, guest_email_pending = NULL, verify_token_hash = NULL, closed_at = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['cancelled', $now, $now, $id, $from]
        );
        $this->auditEvent($scopeRow, $id, $actor, $from, 'cancelled', 'Request withdrawn by the requester');
        $updated = $this->findRequest($id);
        if ($updated === null) return null;
        $this->notifyClosed($updated, 'cancelled', '');
        return $this->presentRequest($updated);
    }

    // ---------------------------------------------------------- admin actions

    /**
     * @return array<string, mixed>|null Null only when the request does not
     * exist. An existing request in a non-approvable state throws
     * (SPEC §11.1: illegal transitions are 422, not 404).
     */
    public function approve(string $requestId, string $adminActor): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        $approved = $this->transitionRequest($row, 'approve', $adminActor, null, 'received', 'approved')
            ?? $this->transitionRequest($row, 'approve', $adminActor, null, 'under_review', 'approved');
        if ($approved === null) {
            throw new \InvalidArgumentException('Request cannot be approved in state ' . Arr::str($row, 'state'));
        }
        return $approved;
    }

    /**
     * @return array<string, mixed>|null Null only when the request does not
     * exist. An existing request in a non-rejectable state throws
     * (SPEC §11.1: illegal transitions are 422, not 404).
     */
    public function reject(string $requestId, string $adminActor, string $reason): ?array
    {
        $reason = trim($reason);
        if ($reason === '') throw new \InvalidArgumentException('A rejection reason is required');
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        $from = Arr::str($row, 'state');
        if (!in_array($from, self::TRANSITIONS['reject'], true)) {
            throw new \InvalidArgumentException('Request cannot be rejected in state ' . $from);
        }
        $id = Arr::str($row, 'id');
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $now = date('Y-m-d H:i:s');
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, rejection_reason = ?, closed_at = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['rejected', $reason, $now, $now, $id, $from]
        );
        $this->auditEvent($scopeRow, $id, $adminActor, $from, 'rejected', 'Request rejected: ' . $reason);
        $updated = $this->findRequest($id);
        if ($updated === null) return null;
        $this->notifyClosed($updated, 'rejected', $reason);
        return $this->presentRequest($updated);
    }

    /**
     * @return array<string, mixed>|null Null only when the request does not
     * exist. An existing request in a non-blockable state throws
     * (SPEC §11.1: illegal transitions are 422, not 404).
     */
    public function block(string $requestId, string $adminActor, string $note): ?array
    {
        $note = trim($note);
        if ($note === '') throw new \InvalidArgumentException('A block note is required');
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        $from = Arr::str($row, 'state');
        if (!in_array($from, self::TRANSITIONS['block'], true)) {
            throw new \InvalidArgumentException('Request cannot be blocked in state ' . $from);
        }
        $id = Arr::str($row, 'id');
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, blocked_reason = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['blocked', $note, date('Y-m-d H:i:s'), $id, $from]
        );
        $this->auditEvent($scopeRow, $id, $adminActor, $from, 'blocked', 'Request blocked: ' . $note);
        $updated = $this->findRequest($id);
        if ($updated === null) return null;
        $this->notifyClosed($updated, 'blocked', $note);
        return $this->presentRequest($updated);
    }

    /**
     * @return array<string, mixed>|null Null only when the request does not
     * exist. An existing request in a non-closable state throws
     * (SPEC §11.1: illegal transitions are 422, not 404).
     */
    public function close(string $requestId, string $adminActor): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        $closed = $this->transitionRequest($row, 'close', $adminActor, null, 'fulfilled', 'closed');
        if ($closed === null) {
            throw new \InvalidArgumentException('Request cannot be closed in state ' . Arr::str($row, 'state'));
        }
        return $closed;
    }

    /**
     * Dry-run preview for an erasure (HARD CONSTRAINT, SPEC §3.3): counts
     * only, writes nothing except the audit event that records the preview.
     * Allowed while the request is still reviewable; fulfilment later
     * refuses to run unless a preview with identical counts exists.
     * @return array{request: array<string, mixed>, preview: list<array<string, mixed>>}|null
     */
    public function dryRun(string $requestId, string $adminActor): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        if (Arr::str($row, 'type') !== 'erasure') throw new \InvalidArgumentException('Dry-run preview applies to erasure requests only');
        $state = Arr::str($row, 'state');
        if (!in_array($state, ['received', 'identity_pending', 'under_review', 'approved', 'blocked'], true)) {
            throw new \InvalidArgumentException('Dry-run preview is not available in state ' . $state);
        }
        $preview = $this->dryRunPreview($row);
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $note = 'Dry-run preview: ' . json_encode(['preview_hash' => $this->previewHash($preview), 'preview' => $preview], JSON_THROW_ON_ERROR);
        $this->auditEvent($scopeRow, $requestId, $adminActor, $state, $state, $note);
        return ['request' => $this->presentRequest($row), 'preview' => $preview];
    }

    /**
     * Fulfil an approved (or blocked, once the block clears) request.
     * Export assembles the file; erasure runs the §4 rules after the
     * dry-run check; rectification applies the correction.
     * @return array<string, mixed>|null
     */
    public function fulfil(string $requestId, string $adminActor, bool $dryRunConfirmed = false): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        $from = Arr::str($row, 'state');
        if (!in_array($from, self::TRANSITIONS['fulfil'], true)) {
            throw new \InvalidArgumentException('Only an approved request can be fulfilled (state: ' . $from . ')');
        }
        $id = Arr::str($row, 'id');
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['fulfilling', date('Y-m-d H:i:s'), $id, $from]
        );
        $this->auditEvent($scopeRow, $id, $adminActor, $from, 'fulfilling', 'Fulfilment started');
        try {
            $type = Arr::str($row, 'type');
            if ($type === 'export') {
                $this->fulfilExport($row, $scopeRow);
            } elseif ($type === 'erasure') {
                $this->fulfilErasure($row, $scopeRow, $dryRunConfirmed);
            } elseif ($type === 'rectification') {
                $this->fulfilRectification($row, $scopeRow);
            } else {
                throw new \RuntimeException('Unknown request type: ' . $type);
            }
        } catch (\Throwable $exception) {
            // A crash mid-fulfilment must leave the request in its
            // pre-fulfilment state with a failed attempt logged — never
            // half-fulfilled (SPEC §3.2). The extended erasure steps are
            // idempotent, so a re-run after a failure is safe.
            $this->exec(
                'UPDATE ext_gdpr_requests SET state = ?, updated_at = ? WHERE id = ? AND state = ?',
                [$from, date('Y-m-d H:i:s'), $id, 'fulfilling']
            );
            $this->auditEvent($scopeRow, $id, $adminActor, 'fulfilling', $from, 'Fulfilment failed: ' . $exception->getMessage());
            error_log('[gdpr-requests] fulfilment failed for request ' . $id . ': ' . $exception->getMessage());
            throw $exception;
        }
        $updated = $this->findRequest($id);
        return $updated === null ? null : $this->presentRequest($updated);
    }

    /**
     * Generic single-step transition (approve / close / confirm). Returns
     * null when the request is not in the expected from-state.
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function transitionRequest(array $row, string $action, string $actor, ?string $note, string $fromState, string $toState): ?array
    {
        if (Arr::str($row, 'state') !== $fromState) return null;
        if (!in_array($fromState, self::TRANSITIONS[$action] ?? [], true)) return null;
        $id = Arr::str($row, 'id');
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $now = date('Y-m-d H:i:s');
        $extra = '';
        $params = [$toState, $now, $id, $fromState];
        if ($toState === 'closed') {
            $extra = ', closed_at = ?';
            $params = [$toState, $now, $now, $id, $fromState];
        }
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?' . $extra . ', updated_at = ? WHERE id = ? AND state = ?',
            $params
        );
        $this->auditEvent($scopeRow, $id, $actor, $fromState, $toState, $note ?? ('Request ' . $action . 'd'));
        $updated = $this->findRequest($id);
        return $updated === null ? null : $this->presentRequest($updated);
    }

    /**
     * Admin detail view: full request + audit trail. The full guest email
     * is visible only while `identity_pending` (SPEC §6.2); afterwards the
     * queue/detail show the domain only. The read itself is audit-logged.
     * @return array<string, mixed>|null
     */
    public function requestDetail(string $requestId, string $adminActor): ?array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return null;
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $this->auditEvent($scopeRow, $requestId, $adminActor, Arr::str($row, 'state'), Arr::str($row, 'state'), 'Request detail viewed');
        $detail = $this->presentRequest($row);
        $detail['details'] = $this->decodeDetails($row);
        $detail['guest_email'] = Arr::str($row, 'state') === 'identity_pending' ? Arr::str($row, 'guest_email_pending') : '';
        $detail['guest_email_domain'] = $this->guestEmailDomain($row);
        $detail['sla_paused_seconds'] = Arr::int($row, 'sla_paused_seconds');
        $detail['verify_expires_at'] = Arr::nullableStr($row, 'verify_expires_at');
        $detail['core_privacy_request_id'] = Arr::nullableStr($row, 'core_privacy_request_id');
        $events = Database::select(
            'SELECT * FROM ext_gdpr_request_events WHERE request_id = ? ORDER BY created_at ASC LIMIT 200',
            [$requestId]
        );
        $detail['events'] = array_values($events);
        return $detail;
    }

    // ------------------------------------------------------------- fulfilment

    /**
     * Export fulfilment: assemble the JSON file (core export + extended
     * sections), store it outside the webroot under its token hash, email
     * the time-limited download link.
     * @param array<string, mixed> $row
     * @param array<string, string> $scopeRow
     */
    private function fulfilExport(array $row, array $scopeRow): void
    {
        $id = Arr::str($row, 'id');
        $settings = $this->settingsRow($scopeRow);
        $payload = $this->assembleExport($row);
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expiresAt = date('Y-m-d H:i:s', time() + $settings['export_download_days'] * 86400);
        $path = $this->exportFilePath($tokenHash);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($path, $encoded) === false) throw new \RuntimeException('Export file could not be written');
        $coreId = $this->corePrivacyRequestId('gdpr-export:' . $id);
        $now = date('Y-m-d H:i:s');
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, download_token_hash = ?, download_expires_at = ?, core_privacy_request_id = ?, fulfilled_at = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['fulfilled', $tokenHash, $expiresAt, $coreId, $now, $now, $id, 'fulfilling']
        );
        $this->auditEvent($scopeRow, $id, 'system', 'fulfilling', 'fulfilled', 'Export assembled (' . count($payload) . ' sections); download link valid until ' . $expiresAt);
        $email = $this->requesterEmail($row);
        if ($email !== '') {
            $this->notify(self::EVENT_EXPORT_READY, $email, [
                'customer_name' => $this->requesterName($row),
                'download_url' => self::apiBaseUrl() . '/api/ext/siro/gdpr-requests/public/download?request_id=' . urlencode($id) . '&token=' . urlencode($token),
                'expires_at' => $expiresAt,
                'request_id' => $id,
            ], $scopeRow, $id);
        }
    }

    /**
     * Erasure fulfilment: blocks first, then the dry-run gate, then the
     * §4 rules (extended set in one transaction, core anonymise, scrub).
     * @param array<string, mixed> $row
     * @param array<string, string> $scopeRow
     */
    private function fulfilErasure(array $row, array $scopeRow, bool $dryRunConfirmed): void
    {
        $id = Arr::str($row, 'id');
        $subject = $this->subjectScope($row);
        if (!$subject['is_guest']) {
            $block = $this->blockReason($subject);
            if ($block !== null) {
                $now = date('Y-m-d H:i:s');
                $this->exec(
                    'UPDATE ext_gdpr_requests SET state = ?, blocked_reason = ?, updated_at = ? WHERE id = ? AND state = ?',
                    ['blocked', $block, $now, $id, 'fulfilling']
                );
                $this->auditEvent($scopeRow, $id, 'system', 'fulfilling', 'blocked', 'Erasure blocked at fulfilment: ' . $block);
                $updated = $this->findRequest($id);
                if ($updated !== null) $this->notifyClosed($updated, 'blocked', $block);
                return;
            }
        }
        if (!$dryRunConfirmed) {
            throw new \InvalidArgumentException('Dry-run preview confirmation is required before an erasure executes');
        }
        $preview = $this->dryRunPreview($row);
        if (!$this->hasDryRunPreview($id, $this->previewHash($preview))) {
            throw new \InvalidArgumentException('Dry-run preview is missing or stale — re-run the preview before fulfilling');
        }
        $this->executeErasure($row, $subject, $preview);
        $coreId = null;
        if (!$subject['is_guest']) {
            $this->privacy()->anonymize((string) $subject['customer_id'], 'gdpr-erasure:' . $id);
            $this->scrubPrivacyPayloads((string) $subject['customer_id']);
            $coreId = $this->corePrivacyRequestId('gdpr-erasure:' . $id);
        }
        $now = date('Y-m-d H:i:s');
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, core_privacy_request_id = ?, fulfilled_at = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['fulfilled', $coreId, $now, $now, $id, 'fulfilling']
        );
        $this->auditEvent($scopeRow, $id, 'system', 'fulfilling', 'fulfilled', 'Erasure executed per dry-run preview (' . count($preview) . ' entities)');
        $updated = $this->findRequest($id);
        if ($updated !== null) $this->notifyClosed($updated, 'fulfilled', '');
    }

    /**
     * Rectification fulfilment: apply the correction to the core record.
     * @param array<string, mixed> $row
     * @param array<string, string> $scopeRow
     */
    private function fulfilRectification(array $row, array $scopeRow): void
    {
        $id = Arr::str($row, 'id');
        $details = $this->decodeDetails($row);
        $field = Arr::str($details, 'field');
        $value = Arr::str($details, 'value');
        if ($field === '' || $value === '') throw new \RuntimeException('Rectification details are missing');
        $customerId = Arr::str($row, 'customer_id');
        $customer = Customer::query()->where('id', $customerId)->get();
        $customerRow = $customer[0] ?? null;
        if ($customerRow === null) throw new \RuntimeException('Customer not found');
        $old = '';
        if (str_starts_with($field, 'address.')) {
            $addressId = Arr::str($details, 'address_id');
            $addresses = Address::query()->where('id', $addressId)->get();
            $address = $addresses[0] ?? null;
            if ($address === null) throw new \RuntimeException('Address not found');
            $column = substr($field, 8);
            /** @var array<string, mixed> $addressData */
            $addressData = Arr::row($address);
            $old = Arr::str($addressData, $column);
            $address->fill([$column => $value]);
            $address->save();
        } else {
            /** @var array<string, mixed> $customerData */
            $customerData = Arr::row($customerRow);
            if ($field === 'phone') {
                // No customers.phone column exists on this base — the phone
                // lives on addresses, so a customer-phone correction
                // updates the customer's first address phone (C2 gate
                // find, 29 Nov 2026: the old setAttribute('phone') +
                // save() would 500 with "no column named phone").
                $addresses = Address::query()->where('customer_id', $customerId)->get();
                $primary = $addresses[0] ?? null;
                if ($primary === null) throw new \RuntimeException('Address not found');
                $old = Arr::str(Arr::row($primary), 'phone');
                $primary->fill(['phone' => $value]);
                $primary->save();
            } else {
                $old = Arr::str($customerData, $field);
                $customerRow->fill([$field => $value]);
                $customerRow->save();
            }
        }
        $now = date('Y-m-d H:i:s');
        $this->exec(
            'UPDATE ext_gdpr_requests SET state = ?, fulfilled_at = ?, updated_at = ? WHERE id = ? AND state = ?',
            ['fulfilled', $now, $now, $id, 'fulfilling']
        );
        $this->auditEvent($scopeRow, $id, 'system', 'fulfilling', 'fulfilled', 'Rectification applied: ' . $field . ': ' . $old . ' → ' . $value);
        $updated = $this->findRequest($id);
        if ($updated !== null) $this->notifyClosed($updated, 'fulfilled', $field . ': ' . $old . ' → ' . $value);
    }

    /**
     * The dry-run preview: per-entity row counts the fulfilment WOULD
     * touch (SPEC §4). Reads counts only; writes nothing.
     * @param array<string, mixed> $row
     * @return list<array{entity: string, action: string, count: int, detail: string}>
     */
    public function dryRunPreview(array $row): array
    {
        $subject = $this->subjectScope($row);
        $customerId = $subject['customer_id'];
        $email = $subject['email'];
        $orderIds = $subject['order_ids'];
        $preview = [];
        $add = static function (string $entity, string $action, int $count, string $detail) use (&$preview): void {
            $preview[] = ['entity' => $entity, 'action' => $action, 'count' => $count, 'detail' => $detail];
        };
        if (!$subject['is_guest'] && $customerId !== null) {
            $add('customers', 'anonymise', 1, 'Email → deleted-<hash>@invalid.local, name → Deleted customer');
            $add('orders', 'retain', count($orderIds), 'Financial records retained; guest_email nulled on ' . count($orderIds) . ' orders');
            $add('invoices', 'retain', $this->countIn('invoices', 'order_id', $orderIds), 'Issued invoices are immutable');
            $add('payments', 'retain', $this->countIn('payments', 'order_id', $orderIds) + $this->countIn('credit_memos', 'order_id', $orderIds), 'Payments + credit memos retained');
            $add('finance_evidence_records', 'retain', $this->countEvidence($customerId, $orderIds), 'Financial evidence retained');
            $add('addresses', 'delete', $this->countWhere('addresses', 'customer_id', $customerId), 'Address rows deleted');
            $add('customer_notification_preferences', 'zero', $this->countWhere('customer_notification_preferences', 'customer_id', $customerId), 'Marketing + transactional flags zeroed');
            $add('consent_audit_events', 'retain', $this->countWhere('consent_audit_events', 'customer_id', $customerId), 'Consent proof retained (GDPR Art. 7(1))');
            $add('privacy_requests', 'scrub', $this->countPrivacyPayloads($customerId), 'Prior export payloads scrubbed to {"purged": true}');
            $add('product_reviews', 'retain-anonymised', $this->countWhere('product_reviews', 'customer_id', $customerId), 'Reviews kept; author resolves to Deleted customer');
            $add('wishlists', 'delete', $this->countWhere('wishlists', 'customer_id', $customerId), 'Wishlist rows deleted');
            $loyalty = $this->loyaltyAccount($customerId);
            $add('loyalty_accounts', 'close-forfeit', $loyalty === null ? 0 : 1, $loyalty === null ? 'No loyalty account' : 'Balance ' . Arr::int($loyalty, 'balance_points') . ' pts forfeited, account closed');
            $add('loyalty_ledger', 'retain', $loyalty === null ? 0 : $this->countWhere('loyalty_ledger', 'customer_id', $customerId), 'Points ledger retained as audit trail');
            $giftBalance = $this->giftBalance($customerId);
            $add('gift_credits', $giftBalance > 0 ? 'block' : 'retain', $this->countWhere('gift_credits', 'owner_customer_id', $customerId), $giftBalance > 0 ? 'Active balance ' . $giftBalance . ' minor BLOCKS erasure' : 'Zero balance; rows retained as liability history');
            $add('gift_credit_ledger', 'retain', $this->countGiftLedger($customerId), 'Gift-credit ledger retained');
            $codes = $this->affiliateCodes($customerId);
            if ($this->hasTable('ext_affiliate_referrers')) {
                $add('ext_affiliate_referrers', 'anonymise', count($codes), 'Referrer link severed (customer_id → null), code deactivated');
                $add('ext_affiliate_ledger', 'forfeit-unpaid', $this->countAffiliateUnpaid($codes), 'Unpaid commission forfeited; paid commission retained');
            }
            $add('subscriptions', 'cancel', $this->countActiveSubscriptions($customerId), 'Active subscriptions cancelled (no refund implied)');
            $add('guest_order_access', 'revoke', $this->countGuestAccess($orderIds), 'Guest order links revoked');
            if ($this->hasTable('ext_abandoned_cart_snapshots')) {
                $add('ext_abandoned_cart_snapshots', 'delete', $this->countWhere('ext_abandoned_cart_snapshots', 'customer_id', $customerId), 'Cart snapshots deleted');
            }
            if ($this->hasTable('ext_review_requests_queue')) {
                $add('ext_review_requests_queue', 'delete-pending/anonymise-sent', $this->countReviewQueue($customerId), 'Pending rows deleted; sent/failed rows anonymised');
            }
            if ($this->hasTable('ext_preorder_queue')) {
                $add('ext_preorder_queue', 'anonymise', $this->countWhere('ext_preorder_queue', 'customer_id', $customerId), 'customer_id → null; queue row retained');
            }
            if ($this->hasTable('ext_email_capture_subscribers')) {
                $add('ext_email_capture_subscribers', 'delete', $this->countEmailCapture($customerId, $email), 'Marketing-list row deleted');
            }
            if ($this->hasTable('ext_product_qa')) {
                $add('ext_product_qa', 'anonymise', $this->countProductQa($subject['name']), 'Asker name → Deleted customer (matched by name)');
            }
            $add('outbox_messages', 'scrub', $this->countOutboxScrub($customerId, $orderIds, $email), 'Payloads containing the email or customer id scrubbed');
            $add('ext_gdpr_requests', 'retain', $this->countWhere('ext_gdpr_requests', 'customer_id', $customerId), 'Own request history retained as compliance proof');
        } else {
            $add('orders', 'anonymise-guest-email', count($orderIds), 'guest_email nulled on ' . count($orderIds) . ' guest orders');
            $add('invoices', 'retain', $this->countIn('invoices', 'order_id', $orderIds), 'Issued invoices are immutable');
            $add('payments', 'retain', $this->countIn('payments', 'order_id', $orderIds) + $this->countIn('credit_memos', 'order_id', $orderIds), 'Payments + credit memos retained');
            $add('guest_order_access', 'revoke', $this->countGuestAccess($orderIds), 'Guest order links revoked');
            if ($this->hasTable('ext_review_requests_queue')) {
                $add('ext_review_requests_queue', 'delete-pending/anonymise-sent', $this->countReviewQueueByEmail($email), 'Pending rows deleted; sent/failed rows anonymised');
            }
            if ($this->hasTable('ext_preorder_queue')) {
                $add('ext_preorder_queue', 'anonymise', $this->countWhere('ext_preorder_queue', 'guest_email', $email), 'guest_email → null; queue row retained');
            }
            if ($this->hasTable('ext_email_capture_subscribers')) {
                $add('ext_email_capture_subscribers', 'delete', $this->countWhere('ext_email_capture_subscribers', 'email', $email), 'Marketing-list row deleted');
            }
            $add('outbox_messages', 'scrub', $this->countOutboxScrub(null, $orderIds, $email), 'Payloads containing the email scrubbed');
        }
        return $preview;
    }

    /**
     * @param list<array{entity: string, action: string, count: int, detail: string}> $preview
     */
    private function previewHash(array $preview): string
    {
        return hash('sha256', json_encode($preview, JSON_THROW_ON_ERROR));
    }

    /**
     * True when a dry-run preview audit event exists whose hash matches
     * the given (freshly computed) preview hash.
     *
     * The check is deliberately "a matching preview exists", not "the
     * latest preview matches": the hash covers the whole preview, so a
     * recorded hash equal to the fresh hash proves a preview describing
     * exactly the current state was shown, and fulfilment executes the
     * freshly computed preview, not the stored one. The previous
     * "latest" lookup (`ORDER BY created_at DESC, id DESC`) was not
     * monotonic — `created_at` is second-precision and `Ids::new()` is
     * random, so two dry-runs in the same second resolved to either one
     * at random (B3 flake). No monotonic ordering exists without a
     * schema change: SQLite `rowid` does not exist on MySQL (a
     * supported deployment driver), and fractional seconds are
     * truncated by MySQL `DATETIME`.
     */
    private function hasDryRunPreview(string $requestId, string $hash): bool
    {
        $events = Database::select(
            "SELECT note FROM ext_gdpr_request_events WHERE request_id = ? AND note LIKE 'Dry-run preview: %'",
            [$requestId]
        );
        foreach ($events as $event) {
            $note = Arr::str($event, 'note');
            $json = substr($note, strlen('Dry-run preview: '));
            $decoded = json_decode($json, true);
            if (!is_array($decoded)) continue;
            if (($decoded['preview_hash'] ?? null) === $hash) return true;
        }
        return false;
    }

    // -------------------------------------------------------- erasure engine

    /**
     * Execute the extended §4 rules (the core anonymise + payload scrub run
     * in fulfilErasure around this call). Every step is idempotent so a
     * re-run after a failed fulfilment is safe. Runs inside one transaction.
     * @param array<string, mixed> $row
     * @param array{customer_id: string|null, email: string, name: string, order_ids: list<string>, is_guest: bool} $subject
     * @param list<array{entity: string, action: string, count: int, detail: string}> $preview
     */
    private function executeErasure(array $row, array $subject, array $preview): void
    {
        $customerId = $subject['customer_id'];
        $email = $subject['email'];
        $orderIds = $subject['order_ids'];
        $now = date('Y-m-d H:i:s');
        Database::transaction(function () use ($customerId, $email, $orderIds, $subject, $now): void {
            if (!$subject['is_guest'] && $customerId !== null) {
                $this->exec('DELETE FROM wishlists WHERE customer_id = ?', [$customerId]);
                $this->exec("UPDATE loyalty_accounts SET balance_points = 0, state = 'closed', updated_at = ? WHERE customer_id = ?", [$now, $customerId]);
                $codes = $this->affiliateCodes($customerId);
                if ($this->hasTable('ext_affiliate_referrers')) {
                    $this->exec("UPDATE ext_affiliate_referrers SET customer_id = NULL, state = 'inactive' WHERE customer_id = ?", [$customerId]);
                }
                if ($codes !== []) {
                    $placeholders = implode(',', array_fill(0, count($codes), '?'));
                    $this->exec("UPDATE ext_affiliate_ledger SET state = 'forfeited' WHERE code IN ({$placeholders}) AND state IN ('pending', 'approved')", $codes);
                }
                /** @var list<Subscription> $subscriptions */
                $subscriptions = Subscription::query()->where('customer_id', $customerId)->whereIn('state', ['active', 'paused', 'past_due', 'dunning', 'cancel_pending'])->get();
                foreach ($subscriptions as $subscription) {
                    $subscription->fill(['state' => 'cancelled', 'cancelled_at' => $now, 'cancellation_effective_at' => $now]);
                    $subscription->save();
                }
                if ($this->hasTable('ext_abandoned_cart_snapshots')) {
                    // The dry-run preview promises this delete (SPEC §4) —
                    // it was missing from the execution (C2 gate find,
                    // 29 Nov 2026).
                    $this->exec('DELETE FROM ext_abandoned_cart_snapshots WHERE customer_id = ?', [$customerId]);
                }
                if ($this->hasTable('ext_review_requests_queue')) {
                    $this->exec("DELETE FROM ext_review_requests_queue WHERE customer_id = ? AND status = 'pending'", [$customerId]);
                    $this->exec("UPDATE ext_review_requests_queue SET customer_email = 'deleted@invalid.local', customer_name = 'Deleted customer' WHERE customer_id = ? AND status <> 'pending'", [$customerId]);
                }
                if ($this->hasTable('ext_preorder_queue')) {
                    $this->exec('UPDATE ext_preorder_queue SET customer_id = NULL WHERE customer_id = ?', [$customerId]);
                }
                if ($this->hasTable('ext_email_capture_subscribers')) {
                    $this->exec('DELETE FROM ext_email_capture_subscribers WHERE customer_id = ? OR email = ?', [$customerId, $email]);
                }
                if ($subject['name'] !== '' && $this->hasTable('ext_product_qa')) {
                    $this->exec("UPDATE ext_product_qa SET customer_name = 'Deleted customer' WHERE customer_name = ?", [$subject['name']]);
                }
            } else {
                if ($orderIds !== []) {
                    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
                    $this->exec("UPDATE orders SET guest_email = NULL WHERE id IN ({$placeholders})", $orderIds);
                    $this->exec("UPDATE guest_order_access SET revoked_at = ? WHERE order_id IN ({$placeholders})", [$now, ...$orderIds]);
                }
                if ($email !== '') {
                    if ($this->hasTable('ext_review_requests_queue')) {
                        $this->exec("DELETE FROM ext_review_requests_queue WHERE customer_email = ? AND status = 'pending'", [$email]);
                        $this->exec("UPDATE ext_review_requests_queue SET customer_email = 'deleted@invalid.local', customer_name = 'Deleted customer' WHERE customer_email = ? AND status <> 'pending'", [$email]);
                    }
                    if ($this->hasTable('ext_preorder_queue')) {
                        $this->exec('UPDATE ext_preorder_queue SET guest_email = NULL WHERE guest_email = ?', [$email]);
                    }
                    if ($this->hasTable('ext_email_capture_subscribers')) {
                        $this->exec('DELETE FROM ext_email_capture_subscribers WHERE email = ?', [$email]);
                    }
                }
            }
            $this->scrubOutbox($customerId, $orderIds, $email);
        });
    }

    /**
     * Assemble the export payload (SPEC §9.2): core export for the core
     * entity set, extended with order lines, invoices, payments, reviews,
     * wishlist, loyalty, gift credit, affiliate, subscriptions and the
     * extension-data sections. Empty sections are present as empty arrays.
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function assembleExport(array $row): array
    {
        $subject = $this->subjectScope($row);
        $orderIds = $subject['order_ids'];
        $id = Arr::str($row, 'id');
        if (!$subject['is_guest'] && $subject['customer_id'] !== null) {
            $customerId = $subject['customer_id'];
            $core = $this->privacy()->export($customerId, 'gdpr-export:' . $id);
            /** @var list<array<string, mixed>> $coreOrders */
            $coreOrders = is_array($core['orders'] ?? null) ? $core['orders'] : [];
            $orders = $this->ordersWithLines($coreOrders, $orderIds);
            return [
                'customer' => is_array($core['customer'] ?? null) ? $core['customer'] : [],
                'orders' => $orders,
                'invoices' => $this->invoiceSummaries($orderIds),
                'addresses' => is_array($core['addresses'] ?? null) ? $core['addresses'] : [],
                'notification_preferences' => is_array($core['notification_preferences'] ?? null) ? $core['notification_preferences'] : [],
                'consents' => is_array($core['consents'] ?? null) ? $core['consents'] : [],
                'payments' => $this->paymentSummaries($orderIds),
                'finance_evidence' => $this->financeEvidence($customerId, $orderIds),
                'reviews' => $this->modelRows(ProductReview::query()->where('customer_id', $customerId)->get(), ['id', 'product_id', 'rating', 'title', 'body', 'status', 'verified_purchase', 'created_at']),
                'wishlist' => $this->modelRows(Wishlist::query()->where('customer_id', $customerId)->get(), ['id', 'product_id', 'variant_id', 'created_at']),
                'loyalty' => $this->loyaltyExport($customerId),
                'gift_credits' => $this->giftCreditExport($customerId),
                'affiliate' => $this->affiliateExport($customerId),
                'subscriptions' => $this->modelRows(Subscription::query()->where('customer_id', $customerId)->get(), ['id', 'plan_id', 'provider', 'currency', 'amount_minor', 'interval', 'state', 'started_at', 'cancelled_at', 'created_at']),
                'extension_data' => $this->extensionDataExport($subject),
                'requests' => $this->ownRequestsExport($customerId, null),
            ];
        }
        $email = $subject['email'];
        return [
            'customer' => null,
            'orders' => $this->ordersWithLines([], $orderIds),
            'invoices' => $this->invoiceSummaries($orderIds),
            'addresses' => [],
            'notification_preferences' => [],
            'consents' => [],
            'payments' => $this->paymentSummaries($orderIds),
            'finance_evidence' => $this->financeEvidence(null, $orderIds),
            'reviews' => [],
            'wishlist' => [],
            'loyalty' => ['account' => null, 'ledger' => []],
            'gift_credits' => [],
            'affiliate' => ['referrer' => null, 'attributions' => [], 'ledger' => []],
            'subscriptions' => [],
            'extension_data' => $this->extensionDataExport($subject),
            'requests' => $this->ownRequestsExport(null, Arr::str($row, 'guest_email_hash')),
        ];
    }

    /**
     * @param list<array<string, mixed>> $coreOrders
     * @param list<string> $orderIds
     * @return list<array<string, mixed>>
     */
    private function ordersWithLines(array $coreOrders, array $orderIds): array
    {
        $byId = [];
        foreach ($coreOrders as $order) {
            $byId[Arr::str($order, 'id')] = $order;
        }
        if ($coreOrders === [] && $orderIds !== []) {
            foreach (Order::query()->whereIn('id', $orderIds)->get() as $order) {
                $byId[Arr::str(Arr::row($order), 'id')] = array_intersect_key(Arr::row($order), array_flip([
                    'id', 'number', 'state', 'currency', 'subtotal_minor', 'shipping_minor',
                    'tax_minor', 'grand_total_minor', 'created_at', 'updated_at',
                ]));
            }
        }
        $linesByOrder = [];
        if ($orderIds !== []) {
            foreach (OrderLine::query()->whereIn('order_id', $orderIds)->get() as $line) {
                $lineRow = Arr::row($line);
                $linesByOrder[Arr::str($lineRow, 'order_id')][] = array_intersect_key($lineRow, array_flip([
                    'id', 'variant_id', 'sku', 'name', 'qty', 'unit_price_minor', 'created_at',
                ]));
            }
        }
        $out = [];
        foreach ($byId as $orderId => $order) {
            $order['lines'] = $linesByOrder[$orderId] ?? [];
            $out[] = $order;
        }
        return $out;
    }

    /**
     * @param list<string> $orderIds
     * @return list<array<string, mixed>>
     */
    private function invoiceSummaries(array $orderIds): array
    {
        if ($orderIds === []) return [];
        return $this->modelRows(Invoice::query()->whereIn('order_id', $orderIds)->get(), ['id', 'number', 'state', 'currency', 'amount_minor', 'issued_at', 'created_at']);
    }

    /**
     * @param list<string> $orderIds
     * @return array<string, mixed>
     */
    private function paymentSummaries(array $orderIds): array
    {
        if ($orderIds === []) return ['payments' => [], 'credit_memos' => []];
        return [
            'payments' => $this->modelRows(\App\Models\Payment::query()->whereIn('order_id', $orderIds)->get(), ['id', 'provider', 'state', 'amount_minor', 'captured_amount_minor', 'refunded_amount_minor', 'currency', 'created_at']),
            'credit_memos' => $this->modelRows(\App\Models\CreditMemo::query()->whereIn('order_id', $orderIds)->get(), ['id', 'number', 'state', 'amount_minor', 'currency', 'reason', 'created_at']),
        ];
    }

    /**
     * @param list<string> $orderIds
     * @return list<array<string, mixed>>
     */
    private function financeEvidence(?string $customerId, array $orderIds): array
    {
        $ids = $orderIds;
        if ($customerId !== null) $ids[] = $customerId;
        if ($ids === []) return [];
        return $this->modelRows(\App\Models\FinanceEvidenceRecord::query()->whereIn('aggregate_id', $ids)->get(), ['id', 'aggregate_type', 'aggregate_id', 'kind', 'retention_until', 'legal_hold', 'created_at']);
    }

    /** @return array<string, mixed> */
    private function loyaltyExport(string $customerId): array
    {
        $account = $this->loyaltyAccount($customerId);
        return [
            'account' => $account === null ? null : array_intersect_key($account, array_flip(['id', 'balance_points', 'state', 'created_at'])),
            'ledger' => $this->modelRows(\App\Models\LoyaltyLedger::query()->where('customer_id', $customerId)->get(), ['id', 'operation', 'points', 'order_id', 'expires_at', 'created_at']),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function giftCreditExport(string $customerId): array
    {
        $credits = Database::select(
            'SELECT id, code, type, amount_minor, balance_minor, currency, state, expires_at, created_at FROM gift_credits WHERE owner_customer_id = ? ORDER BY created_at ASC',
            [$customerId]
        );
        $out = [];
        foreach ($credits as $credit) {

            $creditId = Arr::str($credit, 'id');
            $ledger = Database::select(
                'SELECT id, delta_minor, balance_after_minor, reason, created_at FROM gift_credit_ledger WHERE credit_id = ? ORDER BY created_at ASC',
                [$creditId]
            );
            $credit['ledger'] = array_values($ledger);
            $out[] = $credit;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function affiliateExport(string $customerId): array
    {
        if (!$this->hasTable('ext_affiliate_referrers')) {
            return ['referrer' => null, 'attributions' => [], 'ledger' => []];
        }
        $codes = $this->affiliateCodes($customerId);
        $referrers = Database::select(
            'SELECT id, code, rate, state, created_at FROM ext_affiliate_referrers WHERE customer_id = ? ORDER BY created_at ASC',
            [$customerId]
        );
        if ($codes === []) return ['referrer' => $referrers[0] ?? null, 'attributions' => [], 'ledger' => []];
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $attributions = Database::select(
            "SELECT id, order_id, code, attributed_at FROM ext_affiliate_attributions WHERE code IN ({$placeholders}) ORDER BY attributed_at ASC",
            $codes
        );
        $ledger = Database::select(
            "SELECT id, order_id, code, amount_minor, currency, state, created_at FROM ext_affiliate_ledger WHERE code IN ({$placeholders}) ORDER BY created_at ASC",
            $codes
        );
        return [
            'referrer' => $referrers[0] ?? null,
            'attributions' => array_values($attributions),
            'ledger' => array_values($ledger),
        ];
    }

    /**
     * @param array{customer_id: string|null, email: string, name: string, order_ids: list<string>, is_guest: bool} $subject
     * @return array<string, mixed>
     */
    private function extensionDataExport(array $subject): array
    {
        $customerId = $subject['customer_id'];
        $email = $subject['email'];
        $out = [
            'abandoned_cart_snapshots' => [],
            'review_requests' => [],
            'preorders' => [],
            'email_capture' => null,
            'product_qa' => [],
        ];
        if (!$subject['is_guest'] && $customerId !== null) {
            if ($this->hasTable('ext_abandoned_cart_snapshots')) {
                $out['abandoned_cart_snapshots'] = $this->rowsSelect(
                    'SELECT id, cart_id, snapshot_json, abandoned_at FROM ext_abandoned_cart_snapshots WHERE customer_id = ? ORDER BY abandoned_at ASC',
                    [$customerId]
                );
            }
            if ($this->hasTable('ext_review_requests_queue')) {
                $out['review_requests'] = $this->rowsSelect(
                    'SELECT id, order_id, product_name, status, delivered_at, due_at, sent_at, created_at FROM ext_review_requests_queue WHERE customer_id = ? ORDER BY created_at ASC',
                    [$customerId]
                );
            }
            if ($this->hasTable('ext_preorder_queue')) {
                $out['preorders'] = $this->rowsSelect(
                    'SELECT id, order_id, product_id, state, qty, expected_date_current, created_at FROM ext_preorder_queue WHERE customer_id = ? ORDER BY created_at ASC',
                    [$customerId]
                );
            }
            if ($this->hasTable('ext_email_capture_subscribers')) {
                $subscriber = $this->firstRow(
                    'SELECT id, email, source, consented_at, created_at FROM ext_email_capture_subscribers WHERE customer_id = ? OR email = ? ORDER BY created_at ASC',
                    [$customerId, $email]
                );
                $out['email_capture'] = $subscriber;
            }
            if ($subject['name'] !== '' && $this->hasTable('ext_product_qa')) {
                $out['product_qa'] = $this->rowsSelect(
                    'SELECT id, product_id, customer_name, question, answer, created_at FROM ext_product_qa WHERE customer_name = ? ORDER BY created_at ASC',
                    [$subject['name']]
                );
            }
        } elseif ($email !== '') {
            if ($this->hasTable('ext_review_requests_queue')) {
                $out['review_requests'] = $this->rowsSelect(
                    'SELECT id, order_id, product_name, status, delivered_at, due_at, sent_at, created_at FROM ext_review_requests_queue WHERE customer_email = ? ORDER BY created_at ASC',
                    [$email]
                );
            }
            if ($this->hasTable('ext_preorder_queue')) {
                $out['preorders'] = $this->rowsSelect(
                    'SELECT id, order_id, product_id, state, qty, expected_date_current, created_at FROM ext_preorder_queue WHERE guest_email = ? ORDER BY created_at ASC',
                    [$email]
                );
            }
            if ($this->hasTable('ext_email_capture_subscribers')) {
                $subscriber = $this->firstRow(
                    'SELECT id, email, source, consented_at, created_at FROM ext_email_capture_subscribers WHERE email = ? ORDER BY created_at ASC',
                    [$email]
                );
                $out['email_capture'] = $subscriber;
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function ownRequestsExport(?string $customerId, ?string $guestEmailHash): array
    {
        if ($customerId !== null) {
            $rows = Database::select(
                'SELECT id, type, state, created_at, fulfilled_at, closed_at FROM ext_gdpr_requests WHERE customer_id = ? ORDER BY created_at ASC',
                [$customerId]
            );
        } elseif ($guestEmailHash !== null && $guestEmailHash !== '') {
            $rows = Database::select(
                'SELECT id, type, state, created_at, fulfilled_at, closed_at FROM ext_gdpr_requests WHERE guest_email_hash = ? ORDER BY created_at ASC',
                [$guestEmailHash]
            );
        } else {
            return [];
        }
        return array_values($rows);
    }

    /**
     * @param iterable<mixed> $models
     * @param list<string> $fields
     * @return list<array<string, mixed>>
     */
    private function modelRows(iterable $models, array $fields): array
    {
        $out = [];
        foreach ($models as $model) {
            $out[] = array_intersect_key(Arr::row($model), array_flip($fields));
        }
        return $out;
    }

    // --------------------------------------------------------- subject scope

    /**
     * Resolve the erasure/export subject: profile id + the auth user id
     * member-placed orders are stamped with (same split as Review Requests
     * B-01), or the guest email + its guest orders.
     * @param array<string, mixed> $row
     * @return array{customer_id: string|null, email: string, name: string, order_ids: list<string>, is_guest: bool}
     */
    private function subjectScope(array $row): array
    {
        if (Arr::str($row, 'customer_id') !== '') {
            $customerId = Arr::str($row, 'customer_id');
            $customers = Customer::query()->where('id', $customerId)->get();
            $customer = $customers[0] ?? null;
            /** @var array<string, mixed> $customerRow */
            $customerRow = $customer === null ? [] : Arr::row($customer);
            $email = strtolower(trim(Arr::str($customerRow, 'email')));
            $name = Arr::str($customerRow, 'name');
            $ids = [$customerId];
            if ($email !== '') {
                $user = $this->firstRow('SELECT id FROM users WHERE email = ?', [$email]);
                if ($user !== null) {
                    $userId = (string) Arr::int($user, 'id');
                    if ($userId !== '0' && !in_array($userId, $ids, true)) $ids[] = $userId;
                }
            }
            return ['customer_id' => $customerId, 'email' => $email, 'name' => $name, 'order_ids' => $this->orderIdsForCustomerIds($ids), 'is_guest' => false];
        }
        $email = $this->guestEmailFor($row);
        $orderIds = [];
        if ($email !== '') {
            $orders = Database::select(
                'SELECT id FROM orders WHERE guest_email = ? AND store_id = ? AND channel_id = ?',
                [$email, Arr::str($row, 'store_id'), Arr::str($row, 'channel_id')]
            );
            foreach ($orders as $order) {
                $orderIds[] = Arr::str($order, 'id');
            }
        }
        return ['customer_id' => null, 'email' => $email, 'name' => '', 'order_ids' => $orderIds, 'is_guest' => true];
    }

    /**
     * @param list<string> $customerIds
     * @return list<string>
     */
    private function orderIdsForCustomerIds(array $customerIds): array
    {
        if ($customerIds === []) return [];
        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));
        $rows = Database::select("SELECT id FROM orders WHERE customer_id IN ({$placeholders})", $customerIds);
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = Arr::str($row, 'id');
        }
        return $ids;
    }

    /** @param array{customer_id: string|null, email: string, name: string, order_ids: list<string>, is_guest: bool} $subject */
    private function blockReason(array $subject): ?string
    {
        $customerId = $subject['customer_id'];
        if ($customerId === null) return null;
        if ($this->legalHold($customerId)) return 'legal_hold';
        if ($this->giftBalance($customerId) > 0) return 'gift_credit_balance';
        return null;
    }

    private function legalHold(string $customerId): bool
    {
        $row = $this->firstRow(
            "SELECT id FROM privacy_requests WHERE customer_id = ? AND type = 'legal_hold' AND legal_hold = 1 LIMIT 1",
            [$customerId]
        );
        return $row !== null;
    }

    /** Active gift-credit balance in minor units (state = active only). */
    private function giftBalance(string $customerId): int
    {
        $row = $this->firstRow(
            'SELECT COALESCE(SUM(balance_minor), 0) AS total FROM gift_credits WHERE owner_customer_id = ? AND state = ?',
            [$customerId, 'active']
        );
        return $row === null ? 0 : Arr::int($row, 'total');
    }

    /** @return array<string, mixed>|null */
    private function loyaltyAccount(string $customerId): ?array
    {
        return $this->firstRow(
            'SELECT * FROM loyalty_accounts WHERE customer_id = ?',
            [$customerId]
        );
    }

    /** @return list<string> Referrer codes owned by the customer. */
    private function affiliateCodes(string $customerId): array
    {
        if (!$this->hasTable('ext_affiliate_referrers')) return [];
        $rows = Database::select('SELECT code FROM ext_affiliate_referrers WHERE customer_id = ?', [$customerId]);
        $codes = [];
        foreach ($rows as $row) {
            $code = Arr::str($row, 'code');
            if ($code !== '') $codes[] = $code;
        }
        return $codes;
    }

    /** @param list<string> $codes */
    private function countAffiliateUnpaid(array $codes): int
    {
        if ($codes === [] || !$this->hasTable('ext_affiliate_ledger')) return 0;
        $placeholders = implode(',', array_fill(0, count($codes), '?'));
        $row = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_affiliate_ledger WHERE code IN ({$placeholders}) AND state IN ('pending', 'approved')",
            $codes
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countActiveSubscriptions(string $customerId): int
    {
        $row = $this->firstRow(
            "SELECT COUNT(*) AS n FROM subscriptions WHERE customer_id = ? AND state IN ('active', 'paused', 'past_due', 'dunning', 'cancel_pending')",
            [$customerId]
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /** @param list<string> $orderIds */
    private function countGuestAccess(array $orderIds): int
    {
        if ($orderIds === []) return 0;
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $row = $this->firstRow(
            "SELECT COUNT(*) AS n FROM guest_order_access WHERE order_id IN ({$placeholders}) AND revoked_at IS NULL",
            $orderIds
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countReviewQueue(string $customerId): int
    {
        if (!$this->hasTable('ext_review_requests_queue')) return 0;
        $row = $this->firstRow('SELECT COUNT(*) AS n FROM ext_review_requests_queue WHERE customer_id = ?', [$customerId]);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countReviewQueueByEmail(string $email): int
    {
        if ($email === '' || !$this->hasTable('ext_review_requests_queue')) return 0;
        $row = $this->firstRow('SELECT COUNT(*) AS n FROM ext_review_requests_queue WHERE customer_email = ?', [$email]);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countEmailCapture(string $customerId, string $email): int
    {
        if (!$this->hasTable('ext_email_capture_subscribers')) return 0;
        $row = $this->firstRow(
            'SELECT COUNT(*) AS n FROM ext_email_capture_subscribers WHERE customer_id = ? OR email = ?',
            [$customerId, $email]
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countProductQa(string $name): int
    {
        if ($name === '' || !$this->hasTable('ext_product_qa')) return 0;
        $row = $this->firstRow('SELECT COUNT(*) AS n FROM ext_product_qa WHERE customer_name = ?', [$name]);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countGiftLedger(string $customerId): int
    {
        $row = $this->firstRow(
            'SELECT COUNT(*) AS n FROM gift_credit_ledger WHERE credit_id IN (SELECT id FROM gift_credits WHERE owner_customer_id = ?)',
            [$customerId]
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /** @param list<string> $orderIds */
    private function countEvidence(?string $customerId, array $orderIds): int
    {
        $ids = $orderIds;
        if ($customerId !== null) $ids[] = $customerId;
        if ($ids === []) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $row = $this->firstRow("SELECT COUNT(*) AS n FROM finance_evidence_records WHERE aggregate_id IN ({$placeholders})", $ids);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    private function countPrivacyPayloads(string $customerId): int
    {
        $row = $this->firstRow(
            "SELECT COUNT(*) AS n FROM privacy_requests WHERE customer_id = ? AND result_json IS NOT NULL AND result_json <> ''",
            [$customerId]
        );
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /**
     * @param list<string> $orderIds
     */
    private function countOutboxScrub(?string $customerId, array $orderIds, string $email): int
    {
        $ids = $orderIds;
        if ($customerId !== null) $ids[] = $customerId;
        if ($ids === []) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::select("SELECT payload_json FROM outbox_messages WHERE aggregate_id IN ({$placeholders})", $ids);
        $count = 0;
        foreach ($rows as $row) {

            $payload = Arr::str($row, 'payload_json');
            if ($payload === '') continue;
            if (($email !== '' && str_contains($payload, $email)) || ($customerId !== null && $customerId !== '' && str_contains($payload, $customerId))) $count++;
        }
        return $count;
    }

    private function countWhere(string $table, string $column, string $value): int
    {
        $row = $this->firstRow("SELECT COUNT(*) AS n FROM {$table} WHERE {$column} = ?", [$value]);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /** @param list<string> $values */
    private function countIn(string $table, string $column, array $values): int
    {
        if ($values === []) return 0;
        $placeholders = implode(',', array_fill(0, count($values), '?'));
        $row = $this->firstRow("SELECT COUNT(*) AS n FROM {$table} WHERE {$column} IN ({$placeholders})", $values);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /**
     * Scrub requester identifiers out of outbox payloads (SPEC §4): the
     * row is retained, the PII inside it is replaced with tombstones.
     * @param list<string> $orderIds
     */
    private function scrubOutbox(?string $customerId, array $orderIds, string $email): int
    {
        $ids = $orderIds;
        if ($customerId !== null) $ids[] = $customerId;
        if ($ids === []) return 0;
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::select("SELECT id, payload_json FROM outbox_messages WHERE aggregate_id IN ({$placeholders})", $ids);
        $scrubbed = 0;
        foreach ($rows as $row) {

            $payload = Arr::str($row, 'payload_json');
            if ($payload === '') continue;
            $replaced = $payload;
            if ($email !== '') $replaced = str_replace($email, 'deleted@invalid.local', $replaced);
            if ($customerId !== null && $customerId !== '') $replaced = str_replace($customerId, 'deleted-customer', $replaced);
            if ($replaced !== $payload) {
                $this->exec('UPDATE outbox_messages SET payload_json = ? WHERE id = ?', [$replaced, Arr::str($row, 'id')]);
                $scrubbed++;
            }
        }
        return $scrubbed;
    }

    /** Scrub prior export payloads out of core's privacy_requests rows. */
    private function scrubPrivacyPayloads(string $customerId): void
    {
        $purged = json_encode(['purged' => true, 'purged_at' => date('Y-m-d H:i:s')], JSON_THROW_ON_ERROR);
        $this->exec(
            "UPDATE privacy_requests SET result_json = ? WHERE customer_id = ? AND result_json IS NOT NULL AND result_json <> ''",
            [$purged, $customerId]
        );
    }

    private function corePrivacyRequestId(string $idempotencyKey): ?string
    {
        $row = $this->firstRow('SELECT id FROM privacy_requests WHERE idempotency_key = ?', [$idempotencyKey]);
        return $row === null ? null : Arr::str($row, 'id');
    }

    // -------------------------------------------------------------- due tick

    /**
     * Process one `gdpr-requests.due` tick (SPEC §7.2): expire unverified
     * guest requests, auto-close old fulfilled requests, delete expired
     * export files, purge request records past retention. Never throws.
     * @param array<string, mixed> $payload
     * @return array{expired: int, auto_closed: int, files_deleted: int, purged: int}
     */
    public function onDueTick(array $payload): array
    {
        /** @var array{expired: int, auto_closed: int, files_deleted: int, purged: int} $summary */
        $summary = ['expired' => 0, 'auto_closed' => 0, 'files_deleted' => 0, 'purged' => 0];
        try {
            if (!self::isEnabled()) return $summary;
            $limit = Arr::int($payload, 'limit', 100);
            if ($limit < 1) $limit = 100;
            $now = Arr::str($payload, 'at');
            if ($now === '' || strtotime($now) === false) $now = date('Y-m-d H:i:s');
            $summary['expired'] = $this->expireVerifications($now, $limit);
            $summary['auto_closed'] = $this->autoCloseFulfilled($now, $limit);
            $summary['files_deleted'] = $this->deleteExpiredFiles($now, $limit);
            $summary['purged'] = $this->purgeOldRequests($now);
        } catch (\Throwable $exception) {
            error_log('[gdpr-requests] due tick failed: ' . $exception->getMessage());
        }
        return $summary;
    }

    private function expireVerifications(string $now, int $limit): int
    {
        $rows = Database::select(
            'SELECT * FROM ext_gdpr_requests WHERE state = ? AND verify_expires_at IS NOT NULL AND verify_expires_at <= ? ORDER BY verify_expires_at ASC LIMIT ' . max(1, $limit),
            ['identity_pending', $now]
        );
        $count = 0;
        foreach ($rows as $row) {

            $id = Arr::str($row, 'id');
            $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
            $this->exec(
                'UPDATE ext_gdpr_requests SET state = ?, verify_token_hash = NULL, guest_email_pending = NULL, closed_at = ?, updated_at = ? WHERE id = ? AND state = ?',
                ['expired', $now, $now, $id, 'identity_pending']
            );
            $this->auditEvent($scopeRow, $id, 'system', 'identity_pending', 'expired', 'Verification link expired without a click');
            $updated = $this->findRequest($id);
            if ($updated !== null) $this->notifyClosed($updated, 'expired', 'The verification link expired before it was used. You can submit a new request.');
            $count++;
        }
        return $count;
    }

    private function autoCloseFulfilled(string $now, int $limit): int
    {
        $cutoff = date('Y-m-d H:i:s', strtotime($now) === false ? time() - self::AUTO_CLOSE_DAYS * 86400 : strtotime($now) - self::AUTO_CLOSE_DAYS * 86400);
        $rows = Database::select(
            'SELECT * FROM ext_gdpr_requests WHERE state = ? AND fulfilled_at IS NOT NULL AND fulfilled_at <= ? ORDER BY fulfilled_at ASC LIMIT ' . max(1, $limit),
            ['fulfilled', $cutoff]
        );
        $count = 0;
        foreach ($rows as $row) {

            $id = Arr::str($row, 'id');
            $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
            $this->exec(
                'UPDATE ext_gdpr_requests SET state = ?, closed_at = ?, updated_at = ? WHERE id = ? AND state = ?',
                ['closed', $now, $now, $id, 'fulfilled']
            );
            $this->auditEvent($scopeRow, $id, 'system', 'fulfilled', 'closed', 'Auto-closed 7 days after fulfilment');
            $count++;
        }
        return $count;
    }

    private function deleteExpiredFiles(string $now, int $limit): int
    {
        $rows = Database::select(
            'SELECT * FROM ext_gdpr_requests WHERE state = ? AND download_token_hash IS NOT NULL AND download_expires_at IS NOT NULL AND download_expires_at <= ? ORDER BY download_expires_at ASC LIMIT ' . max(1, $limit),
            ['fulfilled', $now]
        );
        $count = 0;
        foreach ($rows as $row) {

            $id = Arr::str($row, 'id');
            $hash = Arr::str($row, 'download_token_hash');
            $path = $this->exportFilePath($hash);
            if (is_file($path)) @unlink($path);
            $this->exec(
                'UPDATE ext_gdpr_requests SET download_token_hash = NULL, download_expires_at = NULL, updated_at = ? WHERE id = ? AND state = ?',
                [$now, $id, 'fulfilled']
            );
            $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
            $this->auditEvent($scopeRow, $id, 'system', 'fulfilled', 'fulfilled', 'Export file deleted after download expiry');
            $count++;
        }
        return $count;
    }

    private function purgeOldRequests(string $now): int
    {
        $scopes = Database::select(
            "SELECT DISTINCT store_id, channel_id FROM ext_gdpr_requests WHERE state IN ('closed', 'rejected', 'cancelled', 'expired', 'fulfilled')",
            []
        );
        $purged = 0;
        foreach ($scopes as $scopeRow) {

            $settings = $this->settingsRow(['store_id' => Arr::str($scopeRow, 'store_id'), 'channel_id' => Arr::str($scopeRow, 'channel_id')]);
            $cutoff = date('Y-m-d H:i:s', strtotime($now) === false ? time() : strtotime($now) - $settings['request_retention_months'] * 30 * 86400);
            $rows = Database::select(
                "SELECT id, download_token_hash FROM ext_gdpr_requests WHERE store_id = ? AND channel_id = ? AND state IN ('closed', 'rejected', 'cancelled', 'expired', 'fulfilled') AND created_at <= ?",
                [Arr::str($scopeRow, 'store_id'), Arr::str($scopeRow, 'channel_id'), $cutoff]
            );
            foreach ($rows as $row) {

                $id = Arr::str($row, 'id');
                $hash = Arr::str($row, 'download_token_hash');
                if ($hash !== '') {
                    $path = $this->exportFilePath($hash);
                    if (is_file($path)) @unlink($path);
                }
                $this->exec('DELETE FROM ext_gdpr_request_events WHERE request_id = ?', [$id]);
                $this->exec('DELETE FROM ext_gdpr_requests WHERE id = ?', [$id]);
                $purged++;
            }
        }
        if ($purged > 0) error_log('[gdpr-requests] retention purge removed ' . $purged . ' requests');
        return $purged;
    }

    // --------------------------------------------------------------- download

    /**
     * Resolve a guest download link (single-use-hash token, time-limited).
     * @return array{ok: bool, http?: int, error?: string, path?: string, filename?: string}
     */
    public function resolveGuestDownload(string $requestId, string $token): array
    {
        $row = $this->findRequest($requestId);
        if ($row === null) return ['ok' => false, 'http' => 404, 'error' => 'Download not found'];
        return $this->resolveDownload($row, $token === '' ? null : hash('sha256', $token));
    }

    /**
     * Resolve a signed-in shopper's download (session auth, no token).
     * @return array{ok: bool, http?: int, error?: string, path?: string, filename?: string}
     */
    public function resolveShopperDownload(string $requestId, string $customerId): array
    {
        $row = $this->findRequest($requestId);
        if ($row === null || Arr::str($row, 'customer_id') !== $customerId) {
            return ['ok' => false, 'http' => 404, 'error' => 'Download not found'];
        }
        return $this->resolveDownload($row, null);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{ok: bool, http?: int, error?: string, path?: string, filename?: string}
     */
    private function resolveDownload(array $row, ?string $tokenHash): array
    {
        $id = Arr::str($row, 'id');
        if (Arr::str($row, 'type') !== 'export' || Arr::str($row, 'state') !== 'fulfilled') {
            return ['ok' => false, 'http' => 404, 'error' => 'Download not found'];
        }
        $storedHash = Arr::str($row, 'download_token_hash');
        if ($storedHash === '') return ['ok' => false, 'http' => 410, 'error' => 'Download expired'];
        if ($tokenHash !== null && !hash_equals($storedHash, $tokenHash)) {
            return ['ok' => false, 'http' => 404, 'error' => 'Download not found'];
        }
        $expiresAt = Arr::str($row, 'download_expires_at');
        if ($expiresAt !== '' && strtotime($expiresAt) !== false && strtotime($expiresAt) <= time()) {
            return ['ok' => false, 'http' => 410, 'error' => 'Download expired'];
        }
        $path = $this->exportFilePath($storedHash);
        if (!is_file($path)) return ['ok' => false, 'http' => 410, 'error' => 'Download expired'];
        return ['ok' => true, 'path' => $path, 'filename' => 'sirocommerce-personal-data-' . $id . '.json'];
    }

    // ------------------------------------------------------------- admin reads

    /**
     * Admin overview stats for a scope. All counts computed live — no
     * cached counters.
     * @return array{stats: list<array{label: string, value: int|string}>}
     */
    public function overview(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        [$where, $params] = ExtensionScope::where($scopeRow);
        $now = date('Y-m-d H:i:s');
        $counts = [];
        foreach (['received', 'identity_pending', 'under_review', 'approved', 'blocked', 'fulfilling', 'fulfilled'] as $state) {
            $counts[$state] = $this->countScoped($where, $params, "state = '{$state}'");
        }
        $openWhere = "state IN ('received', 'under_review', 'approved', 'blocked', 'fulfilling')";
        $dueSoon = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND {$openWhere} AND sla_due_at > ? AND sla_due_at <= ?",
            [...$params, $now, date('Y-m-d H:i:s', time() + self::DUE_SOON_DAYS * 86400)]
        );
        $overdue = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND {$openWhere} AND sla_due_at <= ?",
            [...$params, $now]
        );
        $fulfilled30 = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND state = 'fulfilled' AND fulfilled_at >= ?",
            [...$params, date('Y-m-d H:i:s', time() - 30 * 86400)]
        );
        $blockedLegal = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND state = 'blocked' AND blocked_reason = ?",
            [...$params, 'legal_hold']
        );
        $blockedGift = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND state = 'blocked' AND blocked_reason = ?",
            [...$params, 'gift_credit_balance']
        );
        $expired = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND state = 'expired'",
            $params
        );
        $oldest = $this->firstRow(
            "SELECT MIN(sla_due_at) AS d FROM ext_gdpr_requests WHERE {$where} AND {$openWhere}",
            $params
        );
        $failedMail = $this->firstRow(
            "SELECT COUNT(*) AS n FROM ext_gdpr_request_events WHERE store_id = ? AND channel_id = ? AND note LIKE 'Notification failed%' AND created_at >= ?",
            [$scopeRow['store_id'], $scopeRow['channel_id'], date('Y-m-d H:i:s', time() - 30 * 86400)]
        );
        return ['stats' => [
            ['label' => 'Received', 'value' => $counts['received']],
            ['label' => 'Awaiting verification', 'value' => $counts['identity_pending']],
            ['label' => 'Under review', 'value' => $counts['under_review']],
            ['label' => 'Approved', 'value' => $counts['approved']],
            ['label' => 'Blocked', 'value' => $counts['blocked']],
            ['label' => 'Fulfilling', 'value' => $counts['fulfilling']],
            ['label' => 'Fulfilled', 'value' => $counts['fulfilled']],
            ['label' => 'Due soon (7 days)', 'value' => $dueSoon === null ? 0 : Arr::int($dueSoon, 'n')],
            ['label' => 'Overdue', 'value' => $overdue === null ? 0 : Arr::int($overdue, 'n')],
            ['label' => 'Fulfilled in last 30 days', 'value' => $fulfilled30 === null ? 0 : Arr::int($fulfilled30, 'n')],
            ['label' => 'Blocked: legal hold', 'value' => $blockedLegal === null ? 0 : Arr::int($blockedLegal, 'n')],
            ['label' => 'Blocked: gift credit', 'value' => $blockedGift === null ? 0 : Arr::int($blockedGift, 'n')],
            ['label' => 'Expired verifications', 'value' => $expired === null ? 0 : Arr::int($expired, 'n')],
            ['label' => 'Failed notifications (30d)', 'value' => $failedMail === null ? 0 : Arr::int($failedMail, 'n')],
            ['label' => 'Oldest open due at', 'value' => $oldest === null ? '' : Arr::str($oldest, 'd')],
        ]];
    }

    /**
     * Admin request queue (overdue first, then earliest due). The queue
     * table never displays full guest emails — guests show as their email
     * domain only (SPEC §6.2).
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function requestsTable(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $now = date('Y-m-d H:i:s');
        $rows = Database::select(
            "SELECT r.*, substr(o.guest_email, instr(o.guest_email, '@') + 1) AS guest_domain FROM ext_gdpr_requests r LEFT JOIN orders o ON o.id = r.guest_order_id WHERE r.store_id = ? AND r.channel_id = ? ORDER BY CASE WHEN r.state IN ('received', 'under_review', 'approved', 'blocked', 'fulfilling') AND r.sla_due_at < ? THEN 0 ELSE 1 END, r.sla_due_at ASC LIMIT 50",
            [$scopeRow['store_id'], $scopeRow['channel_id'], $now]
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = Arr::str($row, 'id');
        }
        $actors = $this->latestAdminActors($ids);
        $columns = [
            ['key' => 'requester', 'label' => 'Requester'],
            ['key' => 'type', 'label' => 'Type'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'created_at', 'label' => 'Submitted at'],
            ['key' => 'sla_due_at', 'label' => 'SLA due at'],
            ['key' => 'admin_actor', 'label' => 'Admin actor'],
        ];
        $out = [];
        foreach ($rows as $row) {

            $id = Arr::str($row, 'id');
            $customerId = Arr::str($row, 'customer_id');
            $domain = Arr::str($row, 'guest_domain');
            $out[] = [
                'id' => $id,
                'requester' => $customerId !== '' ? $customerId : ($domain !== '' ? 'guest@' . $domain : 'guest'),
                'type' => Arr::str($row, 'type'),
                'state' => Arr::str($row, 'state'),
                'created_at' => Arr::str($row, 'created_at'),
                'sla_due_at' => Arr::str($row, 'sla_due_at'),
                'admin_actor' => $actors[$id] ?? '',
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $out]];
    }

    /**
     * Read-only "Direct (core)" list: core's instant export/anonymise
     * executions (privacy_requests), so the admin has one view of all
     * privacy executions (SPEC U10). No actions on these rows.
     * @return array{table: array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}}
     */
    public function directCore(CommerceScope $scope): array
    {
        $rows = Database::select(
            'SELECT id, customer_id, type, state, legal_hold, created_at, completed_at FROM privacy_requests ORDER BY created_at DESC LIMIT 50',
            []
        );
        $columns = [
            ['key' => 'type', 'label' => 'Type'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'customer_id', 'label' => 'Customer'],
            ['key' => 'legal_hold', 'label' => 'Legal hold'],
            ['key' => 'created_at', 'label' => 'Created at'],
            ['key' => 'completed_at', 'label' => 'Completed at'],
        ];
        $out = [];
        foreach ($rows as $row) {

            $out[] = [
                'id' => Arr::str($row, 'id'),
                'type' => Arr::str($row, 'type'),
                'state' => Arr::str($row, 'state'),
                'customer_id' => Arr::str($row, 'customer_id'),
                'legal_hold' => (string) Arr::int($row, 'legal_hold'),
                'created_at' => Arr::str($row, 'created_at'),
                'completed_at' => Arr::str($row, 'completed_at'),
            ];
        }
        return ['table' => ['columns' => $columns, 'rows' => $out]];
    }

    /**
     * @param list<string> $requestIds
     * @return array<string, string> request id → latest admin actor
     */
    private function latestAdminActors(array $requestIds): array
    {
        if ($requestIds === []) return [];
        $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
        $rows = Database::select(
            "SELECT request_id, actor, created_at FROM ext_gdpr_request_events WHERE request_id IN ({$placeholders}) AND actor LIKE 'admin:%' ORDER BY created_at DESC",
            $requestIds
        );
        $out = [];
        foreach ($rows as $row) {

            $id = Arr::str($row, 'request_id');
            if (!isset($out[$id])) $out[$id] = Arr::str($row, 'actor');
        }
        return $out;
    }

    // --------------------------------------------------------------- settings

    /**
     * @return array{enabled: bool, sla_days: int, verify_expiry_days: int, export_download_days: int, request_retention_months: int}
     */
    public function settingsForScope(CommerceScope $scope): array
    {
        return $this->settingsRow(ExtensionScope::fromScope($scope));
    }

    /**
     * @param array<string, string> $scopeRow
     * @return array{enabled: bool, sla_days: int, verify_expiry_days: int, export_download_days: int, request_retention_months: int}
     */
    private function settingsRow(array $scopeRow): array
    {
        $row = $this->firstRow(
            'SELECT * FROM ext_gdpr_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($row === null) {
            return [
                'enabled' => true,
                'sla_days' => self::DEFAULT_SLA_DAYS,
                'verify_expiry_days' => self::DEFAULT_VERIFY_EXPIRY_DAYS,
                'export_download_days' => self::DEFAULT_EXPORT_DOWNLOAD_DAYS,
                'request_retention_months' => self::DEFAULT_REQUEST_RETENTION_MONTHS,
            ];
        }
        return $this->presentSettings($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{enabled: bool, sla_days: int, verify_expiry_days: int, export_download_days: int, request_retention_months: int}
     */
    private function presentSettings(array $row): array
    {
        return [
            'enabled' => Arr::int($row, 'enabled', 1) === 1,
            'sla_days' => $this->clamp(Arr::int($row, 'sla_days', self::DEFAULT_SLA_DAYS), self::MIN_SLA_DAYS, self::MAX_SLA_DAYS),
            'verify_expiry_days' => $this->clamp(Arr::int($row, 'verify_expiry_days', self::DEFAULT_VERIFY_EXPIRY_DAYS), self::MIN_VERIFY_EXPIRY_DAYS, self::MAX_VERIFY_EXPIRY_DAYS),
            'export_download_days' => $this->clamp(Arr::int($row, 'export_download_days', self::DEFAULT_EXPORT_DOWNLOAD_DAYS), self::MIN_EXPORT_DOWNLOAD_DAYS, self::MAX_EXPORT_DOWNLOAD_DAYS),
            'request_retention_months' => $this->clamp(Arr::int($row, 'request_retention_months', self::DEFAULT_REQUEST_RETENTION_MONTHS), self::MIN_REQUEST_RETENTION_MONTHS, self::MAX_REQUEST_RETENTION_MONTHS),
        ];
    }

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        $row = $this->firstRow(
            'SELECT * FROM ext_gdpr_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        $settings = $row === null ? $this->settingsRow($scopeRow) : $this->presentSettings($row);
        return array_merge([
            'id' => $row === null ? null : Arr::str($row, 'id'),
            'store_id' => $scopeRow['store_id'],
            'channel_id' => $scopeRow['channel_id'],
        ], $settings);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveSettings(CommerceScope $scope, array $data): array
    {
        $sla = Arr::int($data, 'sla_days', self::DEFAULT_SLA_DAYS);
        $verify = Arr::int($data, 'verify_expiry_days', self::DEFAULT_VERIFY_EXPIRY_DAYS);
        $download = Arr::int($data, 'export_download_days', self::DEFAULT_EXPORT_DOWNLOAD_DAYS);
        $retention = Arr::int($data, 'request_retention_months', self::DEFAULT_REQUEST_RETENTION_MONTHS);
        if ($sla < self::MIN_SLA_DAYS || $sla > self::MAX_SLA_DAYS) throw new \InvalidArgumentException('sla_days must be between 15 and 30');
        if ($verify < self::MIN_VERIFY_EXPIRY_DAYS || $verify > self::MAX_VERIFY_EXPIRY_DAYS) throw new \InvalidArgumentException('verify_expiry_days must be between 1 and 14');
        if ($download < self::MIN_EXPORT_DOWNLOAD_DAYS || $download > self::MAX_EXPORT_DOWNLOAD_DAYS) throw new \InvalidArgumentException('export_download_days must be between 1 and 14');
        if ($retention < self::MIN_REQUEST_RETENTION_MONTHS || $retention > self::MAX_REQUEST_RETENTION_MONTHS) throw new \InvalidArgumentException('request_retention_months must be between 12 and 36');
        $enabled = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true;
        $scopeRow = ExtensionScope::fromScope($scope);
        $now = date('Y-m-d H:i:s');
        $existing = $this->firstRow(
            'SELECT * FROM ext_gdpr_settings WHERE store_id = ? AND channel_id = ?',
            [$scopeRow['store_id'], $scopeRow['channel_id']]
        );
        if ($existing !== null) {
            $this->exec(
                'UPDATE ext_gdpr_settings SET enabled = ?, sla_days = ?, verify_expiry_days = ?, export_download_days = ?, request_retention_months = ?, updated_at = ? WHERE store_id = ? AND channel_id = ? AND id = ?',
                [$enabled ? 1 : 0, $sla, $verify, $download, $retention, $now, $scopeRow['store_id'], $scopeRow['channel_id'], Arr::str($existing, 'id')]
            );
            return $this->settings($scope);
        }
        $id = Ids::new();
        try {
            Database::table('ext_gdpr_settings')->insert([
                'id' => $id,
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'enabled' => $enabled ? 1 : 0,
                'sla_days' => $sla,
                'verify_expiry_days' => $verify,
                'export_download_days' => $download,
                'request_retention_months' => $retention,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
            $row = $this->firstRow(
                'SELECT * FROM ext_gdpr_settings WHERE store_id = ? AND channel_id = ?',
                [$scopeRow['store_id'], $scopeRow['channel_id']]
            );
            if ($row === null) throw new \RuntimeException('GDPR settings could not be saved');
            return $this->presentSettings($row);
        }
        return $this->settings($scope);
    }

    /** Seed the defaults row for a scope on first enable (idempotent). */
    public function seedSettings(CommerceScope $scope): void
    {
        $scopeRow = ExtensionScope::fromScope($scope);
        if ($this->firstRow('SELECT id FROM ext_gdpr_settings WHERE store_id = ? AND channel_id = ?', [$scopeRow['store_id'], $scopeRow['channel_id']]) !== null) return;
        $this->saveSettings($scope, [
            'enabled' => true,
            'sla_days' => self::DEFAULT_SLA_DAYS,
            'verify_expiry_days' => self::DEFAULT_VERIFY_EXPIRY_DAYS,
            'export_download_days' => self::DEFAULT_EXPORT_DOWNLOAD_DAYS,
            'request_retention_months' => self::DEFAULT_REQUEST_RETENTION_MONTHS,
        ]);
    }

    private function clamp(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    // ----------------------------------------------------------- presentation

    /**
     * Public presentation of a request row. Never exposes token hashes,
     * the pending guest email, or download tokens.
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function presentRequest(array $row): array
    {
        $expiresAt = Arr::str($row, 'download_expires_at');
        $downloadAvailable = Arr::str($row, 'type') === 'export'
            && Arr::str($row, 'state') === 'fulfilled'
            && Arr::str($row, 'download_token_hash') !== ''
            && ($expiresAt === '' || strtotime($expiresAt) === false || strtotime($expiresAt) > time());
        return [
            'id' => Arr::str($row, 'id'),
            'type' => Arr::str($row, 'type'),
            'state' => Arr::str($row, 'state'),
            'is_guest' => Arr::str($row, 'customer_id') === '',
            'customer_id' => Arr::nullableStr($row, 'customer_id'),
            'submitted_at' => Arr::str($row, 'created_at'),
            'sla_due_at' => Arr::str($row, 'sla_due_at'),
            'fulfilled_at' => Arr::nullableStr($row, 'fulfilled_at'),
            'closed_at' => Arr::nullableStr($row, 'closed_at'),
            'blocked_reason' => Arr::nullableStr($row, 'blocked_reason'),
            'rejection_reason' => Arr::nullableStr($row, 'rejection_reason'),
            'download_available' => $downloadAvailable,
            'created_at' => Arr::str($row, 'created_at'),
            'updated_at' => Arr::str($row, 'updated_at'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decodeDetails(array $row): array
    {
        $raw = Arr::str($row, 'details_json');
        if ($raw === '') return [];
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) return [];
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @param array<string, mixed> $row */
    private function guestEmailDomain(array $row): string
    {
        $email = $this->guestEmailFor($row);
        if ($email === '') return '';
        $at = strrpos($email, '@');
        return $at === false ? '' : substr($email, $at + 1);
    }

    /** @param array<string, mixed> $row */
    private function requesterEmail(array $row): string
    {
        if (Arr::str($row, 'customer_id') !== '') {
            $customers = Customer::query()->where('id', Arr::str($row, 'customer_id'))->get();
            $customer = $customers[0] ?? null;
            return $customer === null ? '' : Arr::str(Arr::row($customer), 'email');
        }
        return $this->guestEmailFor($row);
    }

    /** @param array<string, mixed> $row */
    private function requesterName(array $row): string
    {
        if (Arr::str($row, 'customer_id') !== '') {
            $customers = Customer::query()->where('id', Arr::str($row, 'customer_id'))->get();
            $customer = $customers[0] ?? null;
            return $customer === null ? 'Customer' : Arr::str(Arr::row($customer), 'name', 'Customer');
        }
        return 'Guest buyer';
    }

    // ------------------------------------------------------------------ mail

    /**
     * Send a request notification. A failed send never fails or rolls back
     * the state change — it is audit-logged (SPEC §7.1) and the overview
     * surfaces the failure count.
     * @param array<string, mixed> $variables
     * @param array<string, string> $scopeRow
     */
    private function notify(string $event, string $to, array $variables, array $scopeRow, string $requestId): bool
    {
        if ($to === '') return false;
        $sent = MailTemplateRegistry::send($event, $to, $variables);
        if (!$sent) {
            error_log('[gdpr-requests] notification failed: ' . $event . ' to request ' . $requestId);
            $this->auditEvent($scopeRow, $requestId, 'system', null, null, 'Notification failed: ' . $event . ' (mail unconfigured or delivery failed)');
        }
        return $sent;
    }

    /** @param array<string, mixed> $row */
    private function notifyClosed(array $row, string $outcome, string $reason): void
    {
        $email = $this->requesterEmail($row);
        if ($email === '') return;
        $scopeRow = ['store_id' => Arr::str($row, 'store_id'), 'channel_id' => Arr::str($row, 'channel_id')];
        $this->notify(self::EVENT_CLOSED, $email, [
            'customer_name' => $this->requesterName($row),
            'request_type' => Arr::str($row, 'type'),
            'outcome' => $outcome,
            'reason' => $reason,
            'request_id' => Arr::str($row, 'id'),
        ], $scopeRow, Arr::str($row, 'id'));
    }

    // ------------------------------------------------------------------ misc

    /** Whether the extension is enabled (missing row = booted directly, e.g. in a test → enabled). */
    public static function isEnabled(): bool
    {
        try {
            $row = \App\Models\Extension::find(self::EXTENSION_ID);
            if ($row === null) return true;
            return ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The guest verification token. Derived (HMAC of the request id with
     * the server secret) rather than random: the spec requires a resend to
     * reuse the SAME token, but the token is stored only as a SHA-256 hash,
     * so a random token could never be recovered for the resend. The token
     * is still 32 bytes, single-use (hash cleared on first use) and
     * expiry-bound; without the secret (JWT_SECRET) and the 26-char random
     * request id it is unguessable.
     */
    private function verifyToken(string $requestId): string
    {
        $secret = trim((string) Env::get('JWT_SECRET', ''));
        if ($secret === '') $secret = 'gdpr-requests-fallback';
        return bin2hex(hash_hmac('sha256', 'gdpr-verify:' . $requestId, $secret, true));
    }

    /** Default export directory (public for tests / live verification). */
    public static function defaultExportDir(): string
    {
        $base = defined('BASE_PATH') && is_string(BASE_PATH) ? BASE_PATH : dirname(__DIR__, 5);
        return $base . '/storage/app/gdpr-exports';
    }

    private function exportDir(): string
    {
        if ($this->exportDir !== null) return $this->exportDir;
        return self::defaultExportDir();
    }

    private function exportFilePath(string $tokenHash): string
    {
        $dir = $this->exportDir();
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        return $dir . '/' . $tokenHash . '.json';
    }

    private function privacy(): CustomerPrivacyService
    {
        if ($this->privacy !== null) return $this->privacy;
        $resolved = Container::getInstance()->make(CustomerPrivacyService::class);
        if (!$resolved instanceof CustomerPrivacyService) throw new \RuntimeException('Customer privacy service is unavailable');
        return $resolved;
    }

    /** @return array<string, mixed>|null */
    private function findRequest(string $id): ?array
    {
        return $this->firstRow('SELECT * FROM ext_gdpr_requests WHERE id = ?', [$id]);
    }

    /**
     * @param array<string, mixed> $scopeRow
     * @return array<string, mixed>|null
     */
    private function openRequestForCustomer(array $scopeRow, string $customerId, string $type): ?array
    {
        $placeholders = implode(',', array_fill(0, count(self::OPEN_STATES), '?'));
        return $this->firstRow(
            "SELECT * FROM ext_gdpr_requests WHERE store_id = ? AND channel_id = ? AND customer_id = ? AND type = ? AND state IN ({$placeholders}) ORDER BY created_at DESC",
            [$scopeRow['store_id'], $scopeRow['channel_id'], $customerId, $type, ...self::OPEN_STATES]
        );
    }

    /**
     * @param array<string, mixed> $scopeRow
     * @return array<string, mixed>|null
     */
    private function openRequestForGuest(array $scopeRow, string $emailHash, string $type): ?array
    {
        $placeholders = implode(',', array_fill(0, count(self::OPEN_STATES), '?'));
        return $this->firstRow(
            "SELECT * FROM ext_gdpr_requests WHERE store_id = ? AND channel_id = ? AND guest_email_hash = ? AND type = ? AND state IN ({$placeholders}) ORDER BY created_at DESC",
            [$scopeRow['store_id'], $scopeRow['channel_id'], $emailHash, $type, ...self::OPEN_STATES]
        );
    }

    /** @return list<array<string, mixed>> Newest resend events first. */
    private function resendEvents(string $requestId): array
    {
        $rows = Database::select(
            "SELECT * FROM ext_gdpr_request_events WHERE request_id = ? AND note LIKE 'Verification email resent%' ORDER BY created_at DESC, id DESC",
            [$requestId]
        );
        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @param array<string, string> $scopeRow
     */
    private function auditEvent(array $scopeRow, string $requestId, string $actor, ?string $fromState, ?string $toState, string $note): void
    {
        try {
            Database::table('ext_gdpr_request_events')->insert([
                'id' => Ids::new(),
                'store_id' => $scopeRow['store_id'],
                'channel_id' => $scopeRow['channel_id'],
                'request_id' => $requestId,
                'actor' => $actor,
                'from_state' => $fromState,
                'to_state' => $toState,
                'note' => $note,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $exception) {
            error_log('[gdpr-requests] audit event failed: ' . $exception->getMessage());
        }
    }

    /**
     * First-row read that exhausts the cursor. Do NOT use Database::first()
     * here: it fetches one row and returns the cached prepared statement
     * still active, and an active statement blocks DROP TABLE on SQLite
     * (Review Requests PLATFORM-BUG-1). Database::select() fetches all
     * rows, so the cursor is done.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function firstRow(string $sql, array $params = []): ?array
    {
        $rows = Database::select($sql, $params);
        $first = $rows[0] ?? null;
        return is_array($first) ? $first : null;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function rowsSelect(string $sql, array $params = []): array
    {
        return array_values(array_filter(Database::select($sql, $params), 'is_array'));
    }

    /** @param array<int|string, mixed> $params */
    private function exec(string $sql, array $params = []): void
    {
        $stmt = Database::connection()->prepare($sql);
        if ($stmt instanceof \PDOStatement) $stmt->execute($params);
    }

    /**
     * Sibling-extension tables (affiliate, preorder, review-requests,
     * email-capture, product-qa, abandoned-cart) exist only when that
     * extension is installed. The GDPR lane must never 500 an erasure,
     * export or dry-run because a sibling is absent (C2 gate find,
     * 29 Nov 2026): callers skip the section when its table is missing.
     */
    private function hasTable(string $table): bool
    {
        return Schema::hasTable($table);
    }

    /** @param array<int|string, mixed> $params */
    private function countScoped(string $where, array $params, string $extra): int
    {
        $row = $this->firstRow("SELECT COUNT(*) AS n FROM ext_gdpr_requests WHERE {$where} AND {$extra}", $params);
        return $row === null ? 0 : Arr::int($row, 'n');
    }

    /** @param array<string, mixed> $row */
    private function guestEmailFor(array $row): string
    {
        $pending = Arr::str($row, 'guest_email_pending');
        if ($pending !== '') return strtolower(trim($pending));
        $orderId = Arr::str($row, 'guest_order_id');
        if ($orderId === '') return '';
        $order = $this->firstRow('SELECT guest_email FROM orders WHERE id = ?', [$orderId]);
        return $order === null ? '' : strtolower(trim(Arr::str($order, 'guest_email')));
    }
}
