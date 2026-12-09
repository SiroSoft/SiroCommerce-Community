<?php

declare(strict_types=1);

namespace App\Extensions\Siro\DeliverySlots;

use App\Support\CommerceScope;
use App\Support\CommerceScopeException;
use Siro\Core\Controller;
use Siro\Core\Request;
use Siro\Core\Response;

final class DeliverySlotsController extends Controller
{
    public function __construct(private readonly DeliverySlotsService $service = new DeliverySlotsService())
    {
    }

    public function settings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $settings = $this->service->settings($scope);
        return $this->success($settings + ['table' => $this->settingsTable($settings)], 'Delivery slot settings');
    }

    public function update(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'enabled' => 'nullable',
            'timezone' => 'nullable|string|max:64',
            'cutoff_hours' => 'nullable',
            'booking_window_days' => 'nullable',
            'hold_minutes' => 'nullable',
            'require_slot' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->save($scope, $data), 'Delivery slot settings saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function status(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $status = $this->service->status($scope);
        return $this->success($status + ['table' => $this->statusTable($status)], 'Delivery slots status');
    }

    public function windows(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $windows = $this->service->windows($scope);
        return $this->success(
            ['windows' => $windows, 'table' => $this->windowsTable($windows)],
            'Delivery windows'
        );
    }

    public function saveWindow(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'id' => 'nullable|string|max:64',
            'weekday' => 'nullable',
            'start_time' => 'nullable|string|max:5',
            'end_time' => 'nullable|string|max:5',
            'capacity' => 'nullable',
            'fee_minor' => 'nullable',
            'currency' => 'nullable|string|max:3',
            'label' => 'nullable|string|max:128',
            'enabled' => 'nullable',
            'sort' => 'nullable',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveWindow($scope, $data), 'Delivery window saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deleteWindow(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['id' => 'required|string|max:64']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        try {
            return $this->success($this->service->deleteWindow($scope, $id), 'Delivery window deleted');
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function blackouts(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $blackouts = $this->service->blackouts($scope);
        return $this->success(
            ['blackouts' => $blackouts, 'table' => $this->blackoutsTable($blackouts)],
            'Blackout dates'
        );
    }

    public function saveBlackout(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'blackout_date' => 'required|string|max:10',
            'reason' => 'nullable|string|max:255',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            return $this->success($this->service->saveBlackout($scope, $data), 'Blackout date saved');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), 409);
        }
    }

    public function deleteBlackout(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate(['blackout_date' => 'required|string|max:10']);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $date = is_string($data['blackout_date'] ?? null) ? $data['blackout_date'] : '';
            return $this->success($this->service->deleteBlackout($scope, $date), 'Blackout date deleted');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
    }

    public function bookings(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $date = $request->query('date');
        $state = $request->query('state');
        try {
            $bookings = $this->service->bookings(
                $scope,
                is_string($date) ? $date : null,
                is_string($state) ? $state : null
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        }
        return $this->success(
            ['bookings' => $bookings, 'table' => $this->bookingsTable($bookings)],
            'Slot bookings'
        );
    }

    public function availability(Request $request): Response
    {
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        $days = $request->query('days');
        return $this->success(
            $this->service->availability($scope, is_numeric($days) ? (int) $days : null),
            'Delivery slot availability'
        );
    }

    public function select(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'cart_id' => 'required|string|max:64',
            'cart_token' => 'nullable|string|max:128',
            'date' => 'required|string|max:10',
            'window_id' => 'required|string|max:64',
        ]);
        $scope = $this->scope($request);
        if ($scope instanceof Response) {
            return $scope;
        }
        try {
            $booking = $this->service->select(
                $scope,
                is_string($data['cart_id'] ?? null) ? $data['cart_id'] : '',
                is_string($data['cart_token'] ?? null) ? $data['cart_token'] : null,
                is_string($data['date'] ?? null) ? $data['date'] : '',
                is_string($data['window_id'] ?? null) ? $data['window_id'] : ''
            );
            return $this->success(['selection' => $booking], 'Delivery slot held');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), $this->cartErrorStatus($exception));
        }
    }

    public function release(Request $request): Response
    {
        /** @var array<string, mixed> $data */
        $data = $request->validate([
            'cart_id' => 'required|string|max:64',
            'cart_token' => 'nullable|string|max:128',
        ]);
        try {
            $result = $this->service->releaseSelection(
                is_string($data['cart_id'] ?? null) ? $data['cart_id'] : '',
                is_string($data['cart_token'] ?? null) ? $data['cart_token'] : null
            );
            return $this->success($result, 'Delivery slot released');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), $this->cartErrorStatus($exception));
        }
    }

    public function selection(Request $request): Response
    {
        $cartId = $request->query('cart_id');
        $cartToken = $request->query('cart_token');
        try {
            $selection = $this->service->selectionForCart(
                is_string($cartId) ? $cartId : '',
                is_string($cartToken) ? $cartToken : null
            );
            return $this->success(['selection' => $selection], 'Delivery slot selection');
        } catch (\InvalidArgumentException $exception) {
            return $this->error($exception->getMessage(), 422);
        } catch (\RuntimeException $exception) {
            return $this->error($exception->getMessage(), $this->cartErrorStatus($exception));
        }
    }

    /** Cart-token failures are 403, capacity conflicts are 409. */
    private function cartErrorStatus(\RuntimeException $exception): int
    {
        return str_contains($exception->getMessage(), 'not authorized') ? 403 : 409;
    }

    private function scope(Request $request): CommerceScope|Response
    {
        try {
            return CommerceScope::fromRequest($request);
        } catch (CommerceScopeException $exception) {
            return $this->error($exception->getMessage(), 400);
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function settingsTable(array $settings): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'timezone', 'label' => 'Timezone'],
            ['key' => 'cutoff_hours', 'label' => 'Cutoff (hours)'],
            ['key' => 'booking_window_days', 'label' => 'Booking window (days)'],
            ['key' => 'hold_minutes', 'label' => 'Hold (minutes)'],
            ['key' => 'require_slot', 'label' => 'Require slot'],
        ];
        $row = [
            'enabled' => ($settings['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'timezone' => $this->cell($settings['resolved_timezone'] ?? null),
            'cutoff_hours' => $this->cell($settings['cutoff_hours'] ?? null),
            'booking_window_days' => $this->cell($settings['booking_window_days'] ?? null),
            'hold_minutes' => $this->cell($settings['hold_minutes'] ?? null),
            'require_slot' => ($settings['require_slot'] ?? false) === true ? 'Required' : 'Optional',
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param array<string, mixed> $status
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function statusTable(array $status): array
    {
        $columns = [
            ['key' => 'enabled', 'label' => 'Enabled'],
            ['key' => 'timezone', 'label' => 'Timezone'],
            ['key' => 'windows', 'label' => 'Windows'],
            ['key' => 'blackouts', 'label' => 'Blackouts'],
            ['key' => 'upcoming_bookings', 'label' => 'Upcoming bookings'],
            ['key' => 'active_holds', 'label' => 'Active holds'],
        ];
        $row = [
            'enabled' => ($status['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            'timezone' => $this->cell($status['timezone'] ?? null),
            'windows' => $this->cell($status['windows'] ?? null),
            'blackouts' => $this->cell($status['blackouts'] ?? null),
            'upcoming_bookings' => $this->cell($status['upcoming_bookings'] ?? null),
            'active_holds' => $this->cell($status['active_holds'] ?? null),
        ];
        return ['columns' => $columns, 'rows' => [$row]];
    }

    /**
     * @param list<array<string, mixed>> $windows
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function windowsTable(array $windows): array
    {
        $columns = [
            ['key' => 'weekday', 'label' => 'Weekday'],
            ['key' => 'window', 'label' => 'Window'],
            ['key' => 'capacity', 'label' => 'Capacity'],
            ['key' => 'fee', 'label' => 'Fee (minor)'],
            ['key' => 'label', 'label' => 'Label'],
            ['key' => 'enabled', 'label' => 'Enabled'],
        ];
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $rows = [];
        foreach ($windows as $window) {
            $weekday = $window['weekday'] ?? null;
            $rows[] = [
                'weekday' => is_int($weekday) ? ($names[$weekday] ?? (string) $weekday) : '—',
                'window' => $this->cell($window['start_time'] ?? null) . '–' . $this->cell($window['end_time'] ?? null),
                'capacity' => $this->cell($window['capacity'] ?? null),
                'fee' => $this->cell($window['fee_minor'] ?? null) . ' ' . $this->cell($window['currency'] ?? null),
                'label' => $this->cell($window['label'] ?? null),
                'enabled' => ($window['enabled'] ?? false) === true ? 'Enabled' : 'Disabled',
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $blackouts
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function blackoutsTable(array $blackouts): array
    {
        $columns = [
            ['key' => 'blackout_date', 'label' => 'Date'],
            ['key' => 'reason', 'label' => 'Reason'],
        ];
        $rows = [];
        foreach ($blackouts as $blackout) {
            $rows[] = [
                'blackout_date' => $this->cell($blackout['blackout_date'] ?? null),
                'reason' => $this->cell($blackout['reason'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * @param list<array<string, mixed>> $bookings
     * @return array{columns: list<array{key: string, label: string}>, rows: list<array<string, string>>}
     */
    private function bookingsTable(array $bookings): array
    {
        $columns = [
            ['key' => 'slot_date', 'label' => 'Date'],
            ['key' => 'window', 'label' => 'Window'],
            ['key' => 'timezone', 'label' => 'Timezone'],
            ['key' => 'state', 'label' => 'State'],
            ['key' => 'order', 'label' => 'Order'],
            ['key' => 'fee', 'label' => 'Fee (minor)'],
        ];
        $rows = [];
        foreach ($bookings as $booking) {
            $order = $booking['order_number'] ?? null;
            $rows[] = [
                'slot_date' => $this->cell($booking['slot_date'] ?? null),
                'window' => $this->cell($booking['start_time'] ?? null) . '–' . $this->cell($booking['end_time'] ?? null),
                'timezone' => $this->cell($booking['timezone'] ?? null),
                'state' => $this->cell($booking['state'] ?? null),
                'order' => is_string($order) && $order !== '' ? $order : '—',
                'fee' => $this->cell($booking['fee_minor'] ?? null) . ' ' . $this->cell($booking['currency'] ?? null),
            ];
        }
        return ['columns' => $columns, 'rows' => $rows];
    }

    private function cell(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        return is_string($value) && $value !== '' ? $value : '—';
    }
}
