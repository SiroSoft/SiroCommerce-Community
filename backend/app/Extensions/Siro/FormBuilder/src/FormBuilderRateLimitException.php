<?php

declare(strict_types=1);

namespace App\Extensions\Siro\FormBuilder;

/** Per-form, per-IP hourly submission limit exceeded (HTTP 429). */
final class FormBuilderRateLimitException extends \RuntimeException
{
}
