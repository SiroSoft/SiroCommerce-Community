<?php

declare(strict_types=1);

namespace App\Models;

use Siro\Core\Model;

final class Coupon extends Model
{
    protected string $table = 'coupons';

    protected bool $timestamps = false;

    protected array $fillable = [
        'id',
        'code',
        'rules',
        'state',
        // PLATFORM-BUG-5 (28 Nov 2026): CouponRepository::store() always sets
        // 'version' => 1 on create. Without this entry core Model::fill()
        // discards it with an E_USER_WARNING whenever APP_DEBUG=true, and
        // the front controller's display_errors=1 prepends that warning to
        // the JSON body — breaking strict response.json() callers (the
        // loyalty burn form). 'version' is a real column (default 1) read
        // by the optimistic-locking update() path; store() forces it to 1,
        // so no caller can forge an arbitrary version through mass
        // assignment.
        'version',
    ];
}
