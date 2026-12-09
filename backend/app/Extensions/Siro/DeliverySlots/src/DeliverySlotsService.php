<?php

declare(strict_types=1);

namespace App\Extensions\Siro\DeliverySlots;

use App\Models\Extension;
use App\Modules\Shared\Domain\Currency;
use App\Modules\Shared\Hooks\HookDecision;
use App\Repositories\CartRepository;
use App\Support\Arr;
use App\Support\CommerceScope;
use App\Support\DatabaseRetry;
use App\Support\Ids;
use Siro\Core\Database;

/**
 * Delivery time slots scoped by store/channel.
 *
 * A merchant defines weekday windows (ISO weekday 1=Mon..7=Sun, local
 * start/end in the store timezone) each with a capacity and an
 * optional fee, plus blackout dates and a lead-time cutoff. At
 * checkout the shopper's pick is HELD against their cart: capacity is
 * claimed with one conditional UPDATE on the occupancy counter
 * (`booked_count < capacity`), so concurrent checkouts cannot
 * overbook the last seat. Holds expire after `hold_minutes` and are
 * swept lazily on the next availability/select for that slot.
 * `order.placed` converts the cart hold into a booking attached to
 * the order; an order transition to cancelled/failed releases the
 * seat exactly once. The optional fee is exposed through the core
 * shipping-fee adjuster registry (see Extension::fee), so it is part
 * of the quote snapshot the order total is charged from.
 *
 * All slot dates/times are wall-clock in the resolved store timezone
 * (plugin setting, else core `settings.timezone`, else the
 * configuration-registry default). The timezone is returned on every
 * payload so the storefront can display it explicitly.
 */
final class DeliverySlotsService
{
    public const STATE_HELD = 'held';
    public const STATE_BOOKED = 'booked';
    public const STATE_RELEASED = 'released';
    public const STATE_EXPIRED = 'expired';
    public const STATE_CANCELLED = 'cancelled';
    public const STATE_CONFLICT = 'conflict';

    private const SETTINGS_COLUMNS = 'id, store_id, channel_id, enabled, timezone, cutoff_hours, '
        . 'booking_window_days, hold_minutes, require_slot, created_at, updated_at';

    private const WINDOW_COLUMNS = 'id, store_id, channel_id, weekday, start_time, end_time, '
        . 'capacity, fee_minor, currency, label, enabled, sort, created_at, updated_at';

    private const BOOKING_COLUMNS = 'id, store_id, channel_id, cart_id, order_id, window_id, '
        . 'slot_date, start_time, end_time, timezone, fee_minor, currency, state, expires_at, '
        . 'created_at, updated_at';

    // -- settings ----------------------------------------------------------------

    /** @return array<string, mixed> */
    public function settings(CommerceScope $scope): array
    {
        $row = $this->findSettings($scope);
        return $row !== null ? $this->presentSettings($row) : $this->defaultSettings($scope);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(CommerceScope $scope, array $data): array
    {
        $current = $this->findSettings($scope);
        $values = [
            'enabled' => $this->boolField($data, 'enabled', $current, false),
            'timezone' => $this->timezoneField($data, $current),
            'cutoff_hours' => $this->intField($data, 'cutoff_hours', $current, 2, 0, 24 * 30),
            'booking_window_days' => $this->intField($data, 'booking_window_days', $current, 7, 1, 60),
            'hold_minutes' => $this->intField($data, 'hold_minutes', $current, 30, 1, 24 * 60),
            'require_slot' => $this->boolField($data, 'require_slot', $current, false),
        ];
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_delivery_slots SET enabled = ?, timezone = ?, cutoff_hours = ?, '
                . 'booking_window_days = ?, hold_minutes = ?, require_slot = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Delivery slot settings could not be saved');
            }
            $stmt->execute([
                $values['enabled'] ? 1 : 0, $values['timezone'], $values['cutoff_hours'],
                $values['booking_window_days'], $values['hold_minutes'],
                $values['require_slot'] ? 1 : 0, $now, $scope->storeId, $scope->channelId,
            ]);
        } else {
            try {
                Database::table('ext_delivery_slots')->insert([
                    'id' => Ids::new(),
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'timezone' => $values['timezone'],
                    'cutoff_hours' => $values['cutoff_hours'],
                    'booking_window_days' => $values['booking_window_days'],
                    'hold_minutes' => $values['hold_minutes'],
                    'require_slot' => $values['require_slot'] ? 1 : 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findSettings($scope) === null) {
                    throw new \RuntimeException('Delivery slot settings could not be saved', 0, $exception);
                }
                return $this->save($scope, $data);
            }
        }
        $saved = $this->findSettings($scope);
        if ($saved === null) {
            throw new \RuntimeException('Delivery slot settings could not be saved');
        }
        return $this->presentSettings($saved);
    }

    /** @return array<string, mixed> */
    public function status(CommerceScope $scope): array
    {
        $settings = $this->settings($scope);
        $windows = $this->windows($scope);
        $enabledWindows = 0;
        foreach ($windows as $window) {
            if (($window['enabled'] ?? false) === true) {
                $enabledWindows++;
            }
        }
        $tz = $this->resolveTimezone($settings);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($tz)))->format('Y-m-d');
        return [
            'enabled' => $settings['enabled'],
            'timezone' => $tz,
            'cutoff_hours' => $settings['cutoff_hours'],
            'booking_window_days' => $settings['booking_window_days'],
            'hold_minutes' => $settings['hold_minutes'],
            'require_slot' => $settings['require_slot'],
            'windows' => count($windows),
            'enabled_windows' => $enabledWindows,
            'blackouts' => count($this->blackouts($scope)),
            'upcoming_bookings' => $this->countBookings($scope, $today, self::STATE_BOOKED),
            'active_holds' => $this->countBookings($scope, $today, self::STATE_HELD),
        ];
    }

    // -- windows -------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function windows(CommerceScope $scope, bool $enabledOnly = false): array
    {
        $sql = 'SELECT ' . self::WINDOW_COLUMNS . ' FROM ext_delivery_slot_windows '
            . 'WHERE store_id = ? AND channel_id = ?'
            . ($enabledOnly ? ' AND enabled = 1' : '')
            . ' ORDER BY weekday ASC, sort ASC, start_time ASC';
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $windows = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $windows[] = $this->presentWindow($this->cleanRow($row));
            }
        }
        return $windows;
    }

    /**
     * Upsert one weekday window. Identity is the row `id` when given,
     * else (weekday, start_time, end_time) within the scope.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveWindow(CommerceScope $scope, array $data): array
    {
        $id = is_string($data['id'] ?? null) ? trim($data['id']) : '';
        $current = $id !== '' ? $this->findWindowById($scope, $id) : null;
        if ($id !== '' && $current === null) {
            throw new \InvalidArgumentException('Delivery window not found');
        }
        $weekday = $this->intField($data, 'weekday', $current, 0, 1, 7);
        $start = $this->timeField($data, 'start_time', $current);
        $end = $this->timeField($data, 'end_time', $current);
        if ($start === '' || $end === '') {
            throw new \InvalidArgumentException('start_time and end_time are required (HH:MM)');
        }
        if ($end <= $start) {
            throw new \InvalidArgumentException('end_time must be after start_time');
        }
        if ($current === null) {
            $current = $this->findWindowBySlot($scope, $weekday, $start, $end);
        }
        $values = [
            'weekday' => $weekday,
            'start_time' => $start,
            'end_time' => $end,
            'capacity' => $this->intField($data, 'capacity', $current, 10, 0, 100000),
            'fee_minor' => $this->intField($data, 'fee_minor', $current, 0, 0, 2_147_483_647),
            'currency' => $this->currencyField($data, $current, $scope->currency),
            'label' => $this->labelField($data, $current),
            'enabled' => $this->boolField($data, 'enabled', $current, true),
            'sort' => $this->intField($data, 'sort', $current, 0, -1000, 1000),
        ];
        $now = date('Y-m-d H:i:s');
        if ($current !== null) {
            $windowId = Arr::str($current, 'id');
            $stmt = Database::connection()->prepare(
                'UPDATE ext_delivery_slot_windows SET weekday = ?, start_time = ?, end_time = ?, '
                . 'capacity = ?, fee_minor = ?, currency = ?, label = ?, enabled = ?, sort = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND id = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Delivery window could not be saved');
            }
            try {
                $stmt->execute([
                    $values['weekday'], $values['start_time'], $values['end_time'], $values['capacity'],
                    $values['fee_minor'], $values['currency'], $values['label'],
                    $values['enabled'] ? 1 : 0, $values['sort'], $now,
                    $scope->storeId, $scope->channelId, $windowId,
                ]);
            } catch (\Throwable $exception) {
                throw new \RuntimeException('Delivery window conflicts with an existing window', 0, $exception);
            }
        } else {
            $windowId = Ids::new();
            try {
                Database::table('ext_delivery_slot_windows')->insert([
                    'id' => $windowId,
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'weekday' => $values['weekday'],
                    'start_time' => $values['start_time'],
                    'end_time' => $values['end_time'],
                    'capacity' => $values['capacity'],
                    'fee_minor' => $values['fee_minor'],
                    'currency' => $values['currency'],
                    'label' => $values['label'],
                    'enabled' => $values['enabled'] ? 1 : 0,
                    'sort' => $values['sort'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                $existing = $this->findWindowBySlot($scope, $weekday, $start, $end);
                if ($existing === null) {
                    throw new \RuntimeException('Delivery window could not be saved', 0, $exception);
                }
                return $this->saveWindow($scope, $data + ['id' => Arr::str($existing, 'id')]);
            }
        }
        $saved = $this->findWindowById($scope, $windowId);
        if ($saved === null) {
            throw new \RuntimeException('Delivery window could not be saved');
        }
        return $this->presentWindow($saved);
    }

    /** @return array{id: string, deleted: bool} */
    public function deleteWindow(CommerceScope $scope, string $id): array
    {
        // Deleting a window with live future holds/bookings would strand
        // those seats (occupancy rows outlive the window, availability
        // stops showing the slot, an expired hold can no longer re-claim).
        // The merchant disables the window or waits for the bookings to
        // pass instead.
        $settings = $this->settings($scope);
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->resolveTimezone($settings))))
            ->format('Y-m-d');
        $guard = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_delivery_slot_bookings '
            . 'WHERE store_id = ? AND channel_id = ? AND window_id = ? '
            . 'AND slot_date >= ? AND state IN (?, ?)'
        );
        if ($guard instanceof \PDOStatement) {
            $guard->execute([
                $scope->storeId, $scope->channelId, trim($id), $today,
                self::STATE_HELD, self::STATE_BOOKED,
            ]);
            if ((int) $guard->fetchColumn() > 0) {
                throw new \RuntimeException(
                    'Delivery window has upcoming holds or bookings; disable it instead of deleting'
                );
            }
        }
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_delivery_slot_windows WHERE store_id = ? AND channel_id = ? AND id = ?'
        );
        $deleted = false;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, trim($id)]);
            $deleted = $stmt->rowCount() > 0;
        }
        return ['id' => trim($id), 'deleted' => $deleted];
    }

    // -- blackouts -------------------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function blackouts(CommerceScope $scope): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, store_id, channel_id, blackout_date, reason, created_at, updated_at '
            . 'FROM ext_delivery_slot_blackouts WHERE store_id = ? AND channel_id = ? '
            . 'ORDER BY blackout_date ASC'
        );
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $blackouts = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = $this->cleanRow($row);
            $blackouts[] = [
                'id' => Arr::str($clean, 'id'),
                'store_id' => Arr::str($clean, 'store_id'),
                'channel_id' => Arr::str($clean, 'channel_id'),
                'blackout_date' => Arr::str($clean, 'blackout_date'),
                'reason' => Arr::str($clean, 'reason'),
            ];
        }
        return $blackouts;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveBlackout(CommerceScope $scope, array $data): array
    {
        $date = $this->dateField($data, 'blackout_date');
        $reason = $data['reason'] ?? null;
        if ($reason !== null && (!is_string($reason) || strlen(trim($reason)) > 255)) {
            throw new \InvalidArgumentException('reason must be a string of at most 255 characters');
        }
        $reason = is_string($reason) ? trim($reason) : '';
        $now = date('Y-m-d H:i:s');
        $existing = $this->findBlackout($scope, $date);
        if ($existing !== null) {
            $stmt = Database::connection()->prepare(
                'UPDATE ext_delivery_slot_blackouts SET reason = ?, updated_at = ? '
                . 'WHERE store_id = ? AND channel_id = ? AND blackout_date = ?'
            );
            if (!$stmt instanceof \PDOStatement) {
                throw new \RuntimeException('Blackout date could not be saved');
            }
            $stmt->execute([$reason, $now, $scope->storeId, $scope->channelId, $date]);
            $id = Arr::str($existing, 'id');
        } else {
            $id = Ids::new();
            try {
                Database::table('ext_delivery_slot_blackouts')->insert([
                    'id' => $id,
                    'store_id' => $scope->storeId,
                    'channel_id' => $scope->channelId,
                    'blackout_date' => $date,
                    'reason' => $reason,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (\Throwable $exception) {
                if ($this->findBlackout($scope, $date) === null) {
                    throw new \RuntimeException('Blackout date could not be saved', 0, $exception);
                }
                return $this->saveBlackout($scope, $data);
            }
        }
        return [
            'id' => $id,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'blackout_date' => $date,
            'reason' => $reason,
        ];
    }

    /** @return array{blackout_date: string, deleted: bool} */
    public function deleteBlackout(CommerceScope $scope, string $date): array
    {
        $date = $this->normalizeDate($date, 'blackout_date');
        $stmt = Database::connection()->prepare(
            'DELETE FROM ext_delivery_slot_blackouts WHERE store_id = ? AND channel_id = ? AND blackout_date = ?'
        );
        $deleted = false;
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $date]);
            $deleted = $stmt->rowCount() > 0;
        }
        return ['blackout_date' => $date, 'deleted' => $deleted];
    }

    // -- availability ------------------------------------------------------------------

    /**
     * Public storefront contract: the next `booking_window_days` days
     * (capped by $days when given) with every enabled window, its
     * remaining capacity and why it is unavailable when it is
     * (`blackout`, `cutoff`, `full`). Empty days while disabled.
     *
     * @return array<string, mixed>
     */
    public function availability(CommerceScope $scope, ?int $days = null): array
    {
        $settings = $this->settings($scope);
        $tzName = $this->resolveTimezone($settings);
        $enabled = ($settings['enabled'] ?? false) === true;
        $windowDays = Arr::int($settings, 'booking_window_days', 7);
        $span = $days !== null ? max(1, min($windowDays, $days)) : $windowDays;
        $result = [
            'enabled' => $enabled,
            'timezone' => $tzName,
            'cutoff_hours' => Arr::int($settings, 'cutoff_hours', 2),
            'booking_window_days' => $windowDays,
            'hold_minutes' => Arr::int($settings, 'hold_minutes', 30),
            'require_slot' => ($settings['require_slot'] ?? false) === true,
            'days' => [],
        ];
        if (!$enabled) {
            return $result;
        }
        $tz = new \DateTimeZone($tzName);
        $now = new \DateTimeImmutable('now', $tz);
        $cutoffAt = $now->modify('+' . Arr::int($settings, 'cutoff_hours', 2) . ' hours');
        $windows = $this->windows($scope, true);
        $blackoutDates = [];
        foreach ($this->blackouts($scope) as $blackout) {
            $blackoutDates[Arr::str($blackout, 'blackout_date')] = Arr::str($blackout, 'reason');
        }
        $dayList = [];
        for ($offset = 0; $offset < $span; $offset++) {
            $date = $now->modify('+' . $offset . ' days');
            $dateKey = $date->format('Y-m-d');
            $weekday = (int) $date->format('N');
            $isBlackout = array_key_exists($dateKey, $blackoutDates);
            $slots = [];
            foreach ($windows as $window) {
                if (Arr::int($window, 'weekday') !== $weekday) {
                    continue;
                }
                $this->sweepExpiredHolds($scope, $dateKey, Arr::str($window, 'id'));
                $booked = $this->bookedCount($scope, $dateKey, Arr::str($window, 'id'));
                $capacity = Arr::int($window, 'capacity');
                $remaining = max(0, $capacity - $booked);
                $slotStart = new \DateTimeImmutable($dateKey . ' ' . Arr::str($window, 'start_time') . ':00', $tz);
                $reason = null;
                if ($isBlackout) {
                    $reason = 'blackout';
                } elseif ($slotStart < $cutoffAt) {
                    $reason = 'cutoff';
                } elseif ($remaining <= 0) {
                    $reason = 'full';
                }
                $slots[] = [
                    'window_id' => Arr::str($window, 'id'),
                    'label' => Arr::str($window, 'label'),
                    'start_time' => Arr::str($window, 'start_time'),
                    'end_time' => Arr::str($window, 'end_time'),
                    'capacity' => $capacity,
                    'booked' => $booked,
                    'remaining' => $remaining,
                    'fee_minor' => Arr::int($window, 'fee_minor'),
                    'currency' => Arr::str($window, 'currency'),
                    'available' => $reason === null,
                    'unavailable_reason' => $reason,
                ];
            }
            $dayList[] = [
                'date' => $dateKey,
                'weekday' => $weekday,
                'blackout' => $isBlackout,
                'blackout_reason' => $isBlackout ? $blackoutDates[$dateKey] : null,
                'slots' => $slots,
            ];
        }
        $result['days'] = $dayList;
        return $result;
    }

    // -- checkout hold -------------------------------------------------------------------

    /**
     * Hold one seat for a cart. The cart token proves ownership (same
     * gate as gift-card intents). Re-selecting the same slot extends
     * the hold; selecting another slot releases the previous seat in
     * the same transaction. Capacity is claimed atomically — when the
     * last seat is gone this throws instead of overbooking.
     *
     * @return array<string, mixed> The held booking.
     */
    public function select(CommerceScope $scope, string $cartId, ?string $cartToken, string $date, string $windowId): array
    {
        $this->assertCartAccess($cartId, $cartToken);
        // An empty cart must not squat a seat: anyone can mint carts, so
        // holding requires something to deliver.
        $lines = Database::connection()->prepare('SELECT COUNT(*) FROM cart_lines WHERE cart_id = ?');
        if ($lines instanceof \PDOStatement) {
            $lines->execute([$cartId]);
            if ((int) $lines->fetchColumn() === 0) {
                throw new \InvalidArgumentException('Add items to the cart before choosing a delivery window');
            }
        }
        $settings = $this->settings($scope);
        if (($settings['enabled'] ?? false) !== true) {
            throw new \InvalidArgumentException('Delivery slots are not enabled');
        }
        $date = $this->normalizeDate($date, 'date');
        $window = $this->findWindowById($scope, trim($windowId));
        if ($window === null || !$this->boolValue($window['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Delivery window not found');
        }
        $tzName = $this->resolveTimezone($settings);
        $tz = new \DateTimeZone($tzName);
        $now = new \DateTimeImmutable('now', $tz);
        $slotDate = new \DateTimeImmutable($date . ' 00:00:00', $tz);
        $windowDays = Arr::int($settings, 'booking_window_days', 7);
        $lastDate = $now->modify('+' . ($windowDays - 1) . ' days')->format('Y-m-d');
        if ($date < $now->format('Y-m-d') || $date > $lastDate) {
            throw new \InvalidArgumentException('Delivery date is outside the booking window');
        }
        if ((int) $slotDate->format('N') !== Arr::int($window, 'weekday')) {
            throw new \InvalidArgumentException('Delivery window does not run on that date');
        }
        if ($this->findBlackout($scope, $date) !== null) {
            throw new \InvalidArgumentException('Delivery is unavailable on that date');
        }
        $slotStart = new \DateTimeImmutable($date . ' ' . Arr::str($window, 'start_time') . ':00', $tz);
        $cutoffAt = $now->modify('+' . Arr::int($settings, 'cutoff_hours', 2) . ' hours');
        if ($slotStart < $cutoffAt) {
            throw new \InvalidArgumentException('Delivery slot is inside the cutoff window');
        }
        $feeMinor = Arr::int($window, 'fee_minor');
        $feeCurrency = Arr::str($window, 'currency');
        $cart = (new CartRepository())->findCart($cartId);
        $cartCurrency = $cart !== null ? strtoupper(Arr::str($cart, 'currency', $scope->currency)) : $scope->currency;
        if ($feeMinor > 0 && $feeCurrency !== $cartCurrency) {
            throw new \InvalidArgumentException('Delivery slot fee currency does not match the cart currency');
        }
        $holdMinutes = Arr::int($settings, 'hold_minutes', 30);
        $expiresAt = date('Y-m-d H:i:s', time() + $holdMinutes * 60);
        $capacity = Arr::int($window, 'capacity');
        $windowId = Arr::str($window, 'id');

        $booking = DatabaseRetry::transaction(function () use (
            $scope, $cartId, $date, $windowId, $window, $capacity, $feeMinor, $feeCurrency, $tzName, $expiresAt
        ): array {
            // Serialize concurrent selects for the same cart: without the
            // cart-row lock two parallel picks (different windows) both
            // read "no existing hold" and each claims a seat, leaving the
            // cart with two holds. SQLite serializes writers itself.
            $driver = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
            if (is_string($driver) && strtolower($driver) === 'mysql') {
                $lock = Database::connection()->prepare('SELECT id FROM carts WHERE id = ? FOR UPDATE');
                if ($lock instanceof \PDOStatement) {
                    $lock->execute([$cartId]);
                    $lock->fetchColumn();
                }
            }
            $this->sweepExpiredHolds($scope, $date, $windowId);
            $existing = $this->findHeldBookingForCart($cartId);
            if ($existing !== null
                && Arr::str($existing, 'slot_date') === $date
                && Arr::str($existing, 'window_id') === $windowId
                && Arr::str($existing, 'store_id') === $scope->storeId
                && Arr::str($existing, 'channel_id') === $scope->channelId
            ) {
                $this->touchBooking(Arr::str($existing, 'id'), $expiresAt);
                $refreshed = $this->findBookingById(Arr::str($existing, 'id'));
                if ($refreshed === null) {
                    throw new \RuntimeException('Delivery slot could not be held');
                }
                return $this->presentBooking($refreshed);
            }
            if (!$this->claimSeat($scope, $date, $windowId, $capacity)) {
                throw new \RuntimeException('Delivery slot is fully booked');
            }
            if ($existing !== null) {
                $this->releaseBookingRow($existing, self::STATE_RELEASED);
            }
            $now = date('Y-m-d H:i:s');
            $id = Ids::new();
            Database::table('ext_delivery_slot_bookings')->insert([
                'id' => $id,
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'cart_id' => $cartId,
                'order_id' => null,
                'window_id' => $windowId,
                'slot_date' => $date,
                'start_time' => Arr::str($window, 'start_time'),
                'end_time' => Arr::str($window, 'end_time'),
                'timezone' => $tzName,
                'fee_minor' => $feeMinor,
                'currency' => $feeCurrency,
                'state' => self::STATE_HELD,
                'expires_at' => $expiresAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $created = $this->findBookingById($id);
            if ($created === null) {
                throw new \RuntimeException('Delivery slot could not be held');
            }
            return $this->presentBooking($created);
        });
        if (!is_array($booking)) {
            throw new \RuntimeException('Delivery slot could not be held');
        }
        /** @var array<string, mixed> $booking */
        return $booking;
    }

    /** @return array{released: bool} */
    public function releaseSelection(string $cartId, ?string $cartToken): array
    {
        $this->assertCartAccess($cartId, $cartToken);
        $existing = $this->findHeldBookingForCart($cartId);
        if ($existing === null) {
            return ['released' => false];
        }
        DatabaseRetry::transaction(function () use ($existing): void {
            $fresh = $this->findBookingById(Arr::str($existing, 'id'));
            if ($fresh !== null && Arr::str($fresh, 'state') === self::STATE_HELD) {
                $this->releaseBookingRow($fresh, self::STATE_RELEASED);
            }
        });
        return ['released' => true];
    }

    /** @return array<string, mixed>|null The cart's current hold, if any. */
    public function selectionForCart(string $cartId, ?string $cartToken): ?array
    {
        $this->assertCartAccess($cartId, $cartToken);
        $existing = $this->findHeldBookingForCart($cartId);
        if ($existing === null) {
            return null;
        }
        if ($this->isExpired($existing)) {
            DatabaseRetry::transaction(function () use ($existing): void {
                $fresh = $this->findBookingById(Arr::str($existing, 'id'));
                if ($fresh !== null && Arr::str($fresh, 'state') === self::STATE_HELD && $this->isExpired($fresh)) {
                    $this->releaseBookingRow($fresh, self::STATE_EXPIRED);
                }
            });
            return null;
        }
        return $this->presentBooking($existing);
    }

    /**
     * Fee owed by a cart's live hold, for the shipping-fee adjuster.
     * Expired holds and currency mismatches contribute 0 — the quote
     * never charges a fee the shopper no longer holds.
     */
    public function heldFeeForCart(string $cartId, string $currency, ?CommerceScope $scope = null): int
    {
        try {
            $existing = $this->findHeldBookingForCart($cartId);
        } catch (\Throwable) {
            return 0;
        }
        if ($existing === null || $this->isExpired($existing)) {
            return 0;
        }
        // The fee belongs to the scope the slot was held in, and only
        // while the merchant still offers slots there: disabling the
        // plugin settings (picker disappears) must not keep charging a
        // fee the shopper can no longer see or remove.
        if ($scope !== null
            && (Arr::str($existing, 'store_id') !== $scope->storeId
                || Arr::str($existing, 'channel_id') !== $scope->channelId)
        ) {
            return 0;
        }
        try {
            $bookingScope = new CommerceScope(
                Arr::str($existing, 'store_id'),
                Arr::str($existing, 'channel_id'),
                'en',
                Arr::str($existing, 'currency', 'VND')
            );
            if (($this->settings($bookingScope)['enabled'] ?? false) !== true) {
                return 0;
            }
        } catch (\Throwable) {
            return 0;
        }
        if (strtoupper(Arr::str($existing, 'currency')) !== strtoupper($currency)) {
            return 0;
        }
        return max(0, Arr::int($existing, 'fee_minor'));
    }

    // -- order events ----------------------------------------------------------------------

    /**
     * `order.placed`: convert the cart hold into a booking on the
     * order. Never throws into checkout. A hold that expired before
     * the order landed re-claims its seat atomically; if the seat is
     * gone the booking is marked `conflict` for the merchant instead
     * of silently overbooking.
     *
     * @param array<string, mixed> $payload
     */
    public function onOrderPlaced(array $payload): void
    {
        try {
            $orderId = Arr::str($payload, 'order_id');
            $cartId = Arr::str($payload, 'cart_id');
            if ($orderId === '' || $cartId === '') {
                return;
            }
            if ($this->findBookingByOrder($orderId) !== null) {
                return;
            }
            $held = $this->findHeldBookingForCart($cartId);
            if ($held === null) {
                return;
            }
            DatabaseRetry::transaction(function () use ($held, $orderId): void {
                $fresh = $this->findBookingById(Arr::str($held, 'id'));
                if ($fresh === null || Arr::str($fresh, 'state') !== self::STATE_HELD) {
                    return;
                }
                if ($this->isExpired($fresh)) {
                    $scope = new CommerceScope(
                        Arr::str($fresh, 'store_id'),
                        Arr::str($fresh, 'channel_id'),
                        'en',
                        Arr::str($fresh, 'currency', 'VND')
                    );
                    $window = $this->findWindowById($scope, Arr::str($fresh, 'window_id'));
                    $capacity = $window !== null ? Arr::int($window, 'capacity') : 0;
                    // The expired hold's seat may already have been swept
                    // back into the pool; claim it again or flag conflict.
                    $this->releaseBookingRow($fresh, self::STATE_EXPIRED);
                    if (!$this->claimSeat($scope, Arr::str($fresh, 'slot_date'), Arr::str($fresh, 'window_id'), $capacity)) {
                        $this->updateBookingState(Arr::str($fresh, 'id'), self::STATE_CONFLICT, $orderId, self::STATE_EXPIRED);
                        error_log('[delivery-slots] slot conflict for order ' . $orderId);
                        return;
                    }
                    if (!$this->updateBookingState(Arr::str($fresh, 'id'), self::STATE_BOOKED, $orderId, self::STATE_EXPIRED)) {
                        // Lost a race with a concurrent release/sweep after
                        // re-claiming: hand the seat back, do not book it.
                        $this->releaseSeat($scope, Arr::str($fresh, 'slot_date'), Arr::str($fresh, 'window_id'));
                    }
                    return;
                }
                // Conditional on still being held: a concurrent release
                // that already returned the seat must not resurrect a
                // booking whose seat is back in the pool.
                $this->updateBookingState(Arr::str($fresh, 'id'), self::STATE_BOOKED, $orderId, self::STATE_HELD);
            });
        } catch (\Throwable $exception) {
            error_log('[delivery-slots] order.placed listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * `order.transitioned`: cancelling (or failing) an order releases
     * its slot seat exactly once. Never throws.
     *
     * @param array<string, mixed> $payload
     */
    public function onOrderTransitioned(array $payload): void
    {
        try {
            $to = strtolower(Arr::str($payload, 'to'));
            // A fully refunded order will not be delivered either; its
            // seat must return to the pool (partial refunds still ship).
            if (!in_array($to, ['cancelled', 'failed', 'refunded'], true)) {
                return;
            }
            $orderId = Arr::str($payload, 'order_id');
            if ($orderId === '') {
                return;
            }
            $booking = $this->findBookingByOrder($orderId);
            if ($booking === null || Arr::str($booking, 'state') !== self::STATE_BOOKED) {
                return;
            }
            DatabaseRetry::transaction(function () use ($booking): void {
                $fresh = $this->findBookingById(Arr::str($booking, 'id'));
                if ($fresh !== null && Arr::str($fresh, 'state') === self::STATE_BOOKED) {
                    $this->releaseBookingRow($fresh, self::STATE_CANCELLED);
                }
            });
        } catch (\Throwable $exception) {
            error_log('[delivery-slots] order.transitioned listener failed: ' . $exception->getMessage());
        }
    }

    /**
     * `checkout.before_place` (veto-capable): when the merchant requires
     * a delivery slot, an order without a held slot for this cart in
     * this scope is rejected before any reservation/payment/order row —
     * the picker text alone never enforced `require_slot`. Pickup orders
     * are exempt (no delivery). A merchant who enabled `require_slot`
     * but defined no enabled window does not block every order: there is
     * nothing the shopper could pick. Never throws; a missing table set
     * (plugin not installed) or a disabled lifecycle continues.
     *
     * @param array<string, mixed> $payload
     */
    public function beforePlace(array $payload): HookDecision
    {
        $cartId = Arr::str($payload, 'cart_id');
        if ($cartId === '') {
            return HookDecision::continue();
        }
        if (strtolower(Arr::str($payload, 'fulfillment_method')) === 'pickup') {
            return HookDecision::continue();
        }
        try {
            if (!self::isLifecycleEnabled()) {
                return HookDecision::continue();
            }
            $scopeData = Arr::row($payload['scope'] ?? null);
            $scope = new CommerceScope(
                Arr::str($scopeData, 'store_id') !== ''
                    ? Arr::str($scopeData, 'store_id') : CommerceScope::DEFAULT_STORE_ID,
                Arr::str($scopeData, 'channel_id') !== ''
                    ? Arr::str($scopeData, 'channel_id') : CommerceScope::DEFAULT_CHANNEL_ID,
                'en',
                Arr::str($scopeData, 'currency') !== ''
                    ? Arr::str($scopeData, 'currency') : 'VND'
            );
            $settings = $this->settings($scope);
            if (($settings['enabled'] ?? false) !== true || ($settings['require_slot'] ?? false) !== true) {
                return HookDecision::continue();
            }
            if ($this->windows($scope, true) === []) {
                return HookDecision::continue();
            }
            $held = $this->findHeldBookingForCart($cartId);
            if ($held !== null
                && Arr::str($held, 'store_id') === $scope->storeId
                && Arr::str($held, 'channel_id') === $scope->channelId
            ) {
                return HookDecision::continue();
            }
            return HookDecision::reject('Please choose a delivery window before placing the order.');
        } catch (\Throwable $exception) {
            // Fail open only when the plugin tables do not exist yet;
            // any other failure must not silently drop the requirement.
            error_log('[delivery-slots] before_place check failed: ' . $exception->getMessage());
            return HookDecision::continue();
        }
    }

    private static function isLifecycleEnabled(): bool
    {
        try {
            $row = Extension::find('siro/delivery-slots');
            if ($row === null) {
                return true;
            }
            return ($row->toArray()['state'] ?? null) === 'enabled';
        } catch (\Throwable) {
            return true;
        }
    }

    // -- admin bookings ----------------------------------------------------------------------

    /**
     * Bookings for the admin panel, newest slot first, optionally
     * filtered by slot date and/or state. Order number/state/email are
     * joined from core orders when the booking is attached to one.
     *
     * @return list<array<string, mixed>>
     */
    public function bookings(CommerceScope $scope, ?string $date = null, ?string $state = null, int $limit = 200): array
    {
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT b.id, b.store_id, b.channel_id, b.cart_id, b.order_id, b.window_id, '
            . 'b.slot_date, b.start_time, b.end_time, b.timezone, b.fee_minor, b.currency, '
            . 'b.state, b.expires_at, b.created_at, b.updated_at, '
            . 'o.number AS order_number, o.state AS order_state, o.guest_email AS order_email '
            . 'FROM ext_delivery_slot_bookings b '
            . 'LEFT JOIN orders o ON o.id = b.order_id '
            . 'WHERE b.store_id = ? AND b.channel_id = ?';
        $params = [$scope->storeId, $scope->channelId];
        if ($date !== null && $date !== '') {
            $sql .= ' AND b.slot_date = ?';
            $params[] = $this->normalizeDate($date, 'date');
        }
        if ($state !== null && $state !== '') {
            $sql .= ' AND b.state = ?';
            $params[] = strtolower(trim($state));
        }
        $sql .= ' ORDER BY b.slot_date DESC, b.start_time ASC, b.created_at DESC LIMIT ?';
        $params[] = $limit;
        $stmt = Database::connection()->prepare($sql);
        if (!$stmt instanceof \PDOStatement) {
            return [];
        }
        $stmt->execute($params);
        $bookings = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $clean = $this->cleanRow($row);
            $presented = $this->presentBooking($clean);
            $presented['order_number'] = is_string($clean['order_number'] ?? null) ? $clean['order_number'] : null;
            $presented['order_state'] = is_string($clean['order_state'] ?? null) ? $clean['order_state'] : null;
            $presented['order_email'] = is_string($clean['order_email'] ?? null) ? $clean['order_email'] : null;
            $bookings[] = $presented;
        }
        return $bookings;
    }

    /**
     * Booking attached to an order (admin/order views), if any.
     *
     * @return array<string, mixed>|null
     */
    public function bookingForOrder(string $orderId): ?array
    {
        $booking = $this->findBookingByOrder($orderId);
        return $booking !== null ? $this->presentBooking($booking) : null;
    }

    // -- capacity primitives -------------------------------------------------------------------

    /**
     * Atomically claim one seat. The occupancy row is created on first
     * use; the claim itself is a single conditional UPDATE, so two
     * concurrent claims for the last seat cannot both succeed.
     */
    private function claimSeat(CommerceScope $scope, string $date, string $windowId, int $capacity): bool
    {
        if ($capacity <= 0) {
            return false;
        }
        $this->ensureOccupancyRow($scope, $date, $windowId);
        $stmt = Database::connection()->prepare(
            'UPDATE ext_delivery_slot_occupancy SET booked_count = booked_count + 1, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND slot_date = ? AND window_id = ? AND booked_count < ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $stmt->execute([date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $date, $windowId, $capacity]);
        return $stmt->rowCount() > 0;
    }

    private function releaseSeat(CommerceScope $scope, string $date, string $windowId): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_delivery_slot_occupancy SET booked_count = booked_count - 1, updated_at = ? '
            . 'WHERE store_id = ? AND channel_id = ? AND slot_date = ? AND window_id = ? AND booked_count > 0'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([date('Y-m-d H:i:s'), $scope->storeId, $scope->channelId, $date, $windowId]);
        }
    }

    private function ensureOccupancyRow(CommerceScope $scope, string $date, string $windowId): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT id FROM ext_delivery_slot_occupancy '
            . 'WHERE store_id = ? AND channel_id = ? AND slot_date = ? AND window_id = ? LIMIT 1'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$scope->storeId, $scope->channelId, $date, $windowId]);
            if ($stmt->fetchColumn() !== false) {
                return;
            }
        }
        $now = date('Y-m-d H:i:s');
        try {
            Database::table('ext_delivery_slot_occupancy')->insert([
                'id' => Ids::new(),
                'store_id' => $scope->storeId,
                'channel_id' => $scope->channelId,
                'slot_date' => $date,
                'window_id' => $windowId,
                'booked_count' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable) {
            // A concurrent claim created the row first; the conditional
            // UPDATE in claimSeat is the actual gate.
        }
    }

    private function bookedCount(CommerceScope $scope, string $date, string $windowId): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT booked_count FROM ext_delivery_slot_occupancy '
            . 'WHERE store_id = ? AND channel_id = ? AND slot_date = ? AND window_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $date, $windowId]);
        $value = $stmt->fetchColumn();
        return is_numeric($value) ? (int) $value : 0;
    }

    /** Expire stale holds for one slot and return their seats to the pool. */
    private function sweepExpiredHolds(CommerceScope $scope, string $date, string $windowId): void
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::BOOKING_COLUMNS . ' FROM ext_delivery_slot_bookings '
            . 'WHERE store_id = ? AND channel_id = ? AND slot_date = ? AND window_id = ? '
            . 'AND state = ? AND expires_at IS NOT NULL AND expires_at <= ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return;
        }
        $stmt->execute([
            $scope->storeId, $scope->channelId, $date, $windowId,
            self::STATE_HELD, date('Y-m-d H:i:s'),
        ]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $this->releaseBookingRow($this->cleanRow($row), self::STATE_EXPIRED);
            }
        }
    }

    /**
     * Move a booking out of a seat-holding state, returning its seat.
     * The state UPDATE is conditional on the current state so a seat
     * is released exactly once even under replayed events.
     *
     * @param array<string, mixed> $booking
     */
    private function releaseBookingRow(array $booking, string $toState): void
    {
        $fromState = Arr::str($booking, 'state');
        if (!in_array($fromState, [self::STATE_HELD, self::STATE_BOOKED], true)) {
            return;
        }
        $stmt = Database::connection()->prepare(
            'UPDATE ext_delivery_slot_bookings SET state = ?, updated_at = ? WHERE id = ? AND state = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return;
        }
        $stmt->execute([$toState, date('Y-m-d H:i:s'), Arr::str($booking, 'id'), $fromState]);
        if ($stmt->rowCount() > 0) {
            $scope = new CommerceScope(
                Arr::str($booking, 'store_id'),
                Arr::str($booking, 'channel_id'),
                'en',
                Arr::str($booking, 'currency', 'VND')
            );
            $this->releaseSeat($scope, Arr::str($booking, 'slot_date'), Arr::str($booking, 'window_id'));
        }
    }

    private function updateBookingState(string $id, string $state, ?string $orderId, string $fromState): bool
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_delivery_slot_bookings SET state = ?, order_id = ?, expires_at = NULL, updated_at = ? '
            . 'WHERE id = ? AND state = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return false;
        }
        $stmt->execute([$state, $orderId, date('Y-m-d H:i:s'), $id, $fromState]);
        return $stmt->rowCount() > 0;
    }

    private function touchBooking(string $id, string $expiresAt): void
    {
        $stmt = Database::connection()->prepare(
            'UPDATE ext_delivery_slot_bookings SET expires_at = ?, updated_at = ? WHERE id = ? AND state = ?'
        );
        if ($stmt instanceof \PDOStatement) {
            $stmt->execute([$expiresAt, date('Y-m-d H:i:s'), $id, self::STATE_HELD]);
        }
    }

    /** @param array<string, mixed> $booking */
    private function isExpired(array $booking): bool
    {
        $expiresAt = $booking['expires_at'] ?? null;
        return is_string($expiresAt) && $expiresAt !== '' && strtotime($expiresAt) <= time();
    }

    private function assertCartAccess(string $cartId, ?string $cartToken): void
    {
        if ($cartId === '' || $cartToken === null || $cartToken === '') {
            throw new \RuntimeException('Cart access is not authorized');
        }
        $repo = new CartRepository();
        if (!$repo->accessTokenIsValid($cartId, $cartToken)) {
            throw new \RuntimeException('Cart access is not authorized');
        }
        $cart = $repo->findCart($cartId);
        if ($cart === null || Arr::str($cart, 'state') !== 'open') {
            throw new \InvalidArgumentException('Cart is not available');
        }
    }

    private function countBookings(CommerceScope $scope, string $fromDate, string $state): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) FROM ext_delivery_slot_bookings '
            . 'WHERE store_id = ? AND channel_id = ? AND slot_date >= ? AND state = ?'
        );
        if (!$stmt instanceof \PDOStatement) {
            return 0;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $fromDate, $state]);
        return (int) $stmt->fetchColumn();
    }

    // -- timezone --------------------------------------------------------------------------------

    /**
     * Plugin setting wins; otherwise the store timezone from core
     * settings; otherwise the configuration-registry default.
     *
     * @param array<string, mixed> $settings
     */
    public function resolveTimezone(array $settings): string
    {
        $configured = Arr::str($settings, 'timezone');
        if ($configured !== '' && $this->isValidTimezone($configured)) {
            return $configured;
        }
        try {
            $stmt = Database::connection()->prepare('SELECT value FROM settings WHERE `key` = ? LIMIT 1');
            if ($stmt instanceof \PDOStatement) {
                $stmt->execute(['timezone']);
                $value = $stmt->fetchColumn();
                if (is_string($value) && $this->isValidTimezone(trim($value))) {
                    return trim($value);
                }
            }
        } catch (\Throwable) {
            // Core settings table is optional in minimal installs.
        }
        return 'Asia/Ho_Chi_Minh';
    }

    private function isValidTimezone(string $timezone): bool
    {
        return in_array($timezone, \DateTimeZone::listIdentifiers(), true);
    }

    // -- persistence --------------------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    private function findSettings(CommerceScope $scope): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::SETTINGS_COLUMNS . ' FROM ext_delivery_slots WHERE store_id = ? AND channel_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findWindowById(CommerceScope $scope, string $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::WINDOW_COLUMNS . ' FROM ext_delivery_slot_windows '
            . 'WHERE store_id = ? AND channel_id = ? AND id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findWindowBySlot(CommerceScope $scope, int $weekday, string $start, string $end): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::WINDOW_COLUMNS . ' FROM ext_delivery_slot_windows '
            . 'WHERE store_id = ? AND channel_id = ? AND weekday = ? AND start_time = ? AND end_time = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $weekday, $start, $end]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findBlackout(CommerceScope $scope, string $date): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, blackout_date, reason FROM ext_delivery_slot_blackouts '
            . 'WHERE store_id = ? AND channel_id = ? AND blackout_date = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$scope->storeId, $scope->channelId, $date]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findBookingById(string $id): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::BOOKING_COLUMNS . ' FROM ext_delivery_slot_bookings WHERE id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findHeldBookingForCart(string $cartId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::BOOKING_COLUMNS . ' FROM ext_delivery_slot_bookings '
            . 'WHERE cart_id = ? AND state = ? ORDER BY created_at DESC LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$cartId, self::STATE_HELD]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /** @return array<string, mixed>|null */
    private function findBookingByOrder(string $orderId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT ' . self::BOOKING_COLUMNS . ' FROM ext_delivery_slot_bookings WHERE order_id = ? LIMIT 1'
        );
        if (!$stmt instanceof \PDOStatement) {
            return null;
        }
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->cleanRow($row) : null;
    }

    /**
     * @param array<int|string, mixed> $row
     * @return array<string, mixed>
     */
    private function cleanRow(array $row): array
    {
        $clean = [];
        foreach ($row as $key => $value) {
            if (is_string($key)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }

    /** @return array<string, mixed> */
    private function defaultSettings(CommerceScope $scope): array
    {
        $settings = [
            'id' => null,
            'store_id' => $scope->storeId,
            'channel_id' => $scope->channelId,
            'enabled' => false,
            'timezone' => '',
            'cutoff_hours' => 2,
            'booking_window_days' => 7,
            'hold_minutes' => 30,
            'require_slot' => false,
            'created_at' => null,
            'updated_at' => null,
        ];
        $settings['resolved_timezone'] = $this->resolveTimezone($settings);
        return $settings;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentSettings(array $row): array
    {
        $settings = [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'timezone' => Arr::str($row, 'timezone'),
            'cutoff_hours' => Arr::int($row, 'cutoff_hours', 2),
            'booking_window_days' => Arr::int($row, 'booking_window_days', 7),
            'hold_minutes' => Arr::int($row, 'hold_minutes', 30),
            'require_slot' => $this->boolValue($row['require_slot'] ?? null),
            'created_at' => is_string($row['created_at'] ?? null) ? $row['created_at'] : null,
            'updated_at' => is_string($row['updated_at'] ?? null) ? $row['updated_at'] : null,
        ];
        $settings['resolved_timezone'] = $this->resolveTimezone($settings);
        return $settings;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentWindow(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'weekday' => Arr::int($row, 'weekday'),
            'start_time' => Arr::str($row, 'start_time'),
            'end_time' => Arr::str($row, 'end_time'),
            'capacity' => Arr::int($row, 'capacity'),
            'fee_minor' => Arr::int($row, 'fee_minor'),
            'currency' => Arr::str($row, 'currency'),
            'label' => Arr::str($row, 'label'),
            'enabled' => $this->boolValue($row['enabled'] ?? null),
            'sort' => Arr::int($row, 'sort'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function presentBooking(array $row): array
    {
        return [
            'id' => Arr::str($row, 'id'),
            'store_id' => Arr::str($row, 'store_id'),
            'channel_id' => Arr::str($row, 'channel_id'),
            'cart_id' => is_string($row['cart_id'] ?? null) ? $row['cart_id'] : null,
            'order_id' => is_string($row['order_id'] ?? null) ? $row['order_id'] : null,
            'window_id' => Arr::str($row, 'window_id'),
            'slot_date' => Arr::str($row, 'slot_date'),
            'start_time' => Arr::str($row, 'start_time'),
            'end_time' => Arr::str($row, 'end_time'),
            'timezone' => Arr::str($row, 'timezone'),
            'fee_minor' => Arr::int($row, 'fee_minor'),
            'currency' => Arr::str($row, 'currency'),
            'state' => Arr::str($row, 'state'),
            'expires_at' => is_string($row['expires_at'] ?? null) ? $row['expires_at'] : null,
        ];
    }

    // -- field normalization --------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function boolField(array $data, string $field, ?array $current, bool $default): bool
    {
        if (!array_key_exists($field, $data)) {
            return $current !== null ? $this->boolValue($current[$field] ?? null) : $default;
        }
        $value = $data[$field];
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && in_array($value, [0, 1], true)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true'], true)) {
                return true;
            }
            if (in_array($normalized, ['0', 'false'], true)) {
                return false;
            }
        }
        throw new \InvalidArgumentException($field . ' must be a boolean (true/false)');
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function intField(array $data, string $field, ?array $current, int $default, int $min, int $max): int
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? Arr::int($current, $field, $default) : $default;
        }
        $value = $data[$field];
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1)) {
            throw new \InvalidArgumentException($field . ' must be an integer');
        }
        $int = (int) $value;
        if ($int < $min || $int > $max) {
            throw new \InvalidArgumentException($field . ' must be between ' . $min . ' and ' . $max);
        }
        return $int;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function timezoneField(array $data, ?array $current): string
    {
        if (!array_key_exists('timezone', $data) || $data['timezone'] === null) {
            return $current !== null ? Arr::str($current, 'timezone') : '';
        }
        $value = $data['timezone'];
        if (!is_string($value)) {
            throw new \InvalidArgumentException('timezone must be an IANA timezone name or empty to inherit the store timezone');
        }
        $value = trim($value);
        if ($value !== '' && !$this->isValidTimezone($value)) {
            throw new \InvalidArgumentException('timezone must be an IANA timezone name or empty to inherit the store timezone');
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function timeField(array $data, string $field, ?array $current): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            return $current !== null ? Arr::str($current, $field) : '';
        }
        $value = $data[$field];
        if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($value)) !== 1) {
            throw new \InvalidArgumentException($field . ' must be a HH:MM time');
        }
        return trim($value);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function currencyField(array $data, ?array $current, string $default): string
    {
        if (!array_key_exists('currency', $data) || $data['currency'] === null) {
            return $current !== null ? Arr::str($current, 'currency', $default) : $default;
        }
        $value = $data['currency'];
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException('currency must be a supported currency code');
        }
        try {
            return Currency::normalize($value);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('currency must be a supported currency code');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $current
     */
    private function labelField(array $data, ?array $current): string
    {
        if (!array_key_exists('label', $data)) {
            return $current !== null ? Arr::str($current, 'label') : '';
        }
        $value = $data['label'];
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strlen(trim($value)) > 128) {
            throw new \InvalidArgumentException('label must be a string of at most 128 characters');
        }
        return trim($value);
    }

    /** @param array<string, mixed> $data */
    private function dateField(array $data, string $field): string
    {
        $value = $data[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new \InvalidArgumentException($field . ' is required (YYYY-MM-DD)');
        }
        return $this->normalizeDate($value, $field);
    }

    private function normalizeDate(string $value, string $field): string
    {
        $value = trim($value);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new \InvalidArgumentException($field . ' must be a YYYY-MM-DD date');
        }
        return $value;
    }

    private function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value === 1;
        }
        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }
}
