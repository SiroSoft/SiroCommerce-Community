<?php

declare(strict_types=1);

/**
 * Mounted by ExtensionRouteLoader under /api/ext/siro/form-builder/.
 * Rows: [method, relative path, [controller, action], middleware tokens].
 * admin/* requires the manifest permission; public/* is the storefront
 * contract (published forms only, guest submission with honeypot +
 * rate limit). Mutations also get Idempotency-Key enforcement from the
 * loader.
 */

use App\Extensions\Siro\FormBuilder\FormBuilderController;

require_once __DIR__ . '/src/FormBuilderRateLimitException.php';
require_once __DIR__ . '/src/FormBuilderService.php';
require_once __DIR__ . '/src/FormBuilderController.php';

return [
    ['GET', 'admin/forms', [FormBuilderController::class, 'forms'], ['cap:form-builder:manage', 'throttle:60,1']],
    ['POST', 'admin/forms', [FormBuilderController::class, 'saveForm'], ['cap:form-builder:manage', 'throttle:20,1']],
    ['POST', 'admin/forms/publish', [FormBuilderController::class, 'publishForm'], ['cap:form-builder:manage', 'throttle:20,1']],
    ['POST', 'admin/forms/delete', [FormBuilderController::class, 'deleteForm'], ['cap:form-builder:manage', 'throttle:20,1']],
    ['GET', 'admin/submissions', [FormBuilderController::class, 'submissions'], ['cap:form-builder:manage', 'throttle:60,1']],
    ['POST', 'admin/submissions/status', [FormBuilderController::class, 'submissionStatus'], ['cap:form-builder:manage', 'throttle:20,1']],
    ['GET', 'admin/submissions/export', [FormBuilderController::class, 'exportSubmissions'], ['cap:form-builder:manage', 'throttle:20,1']],
    ['GET', 'admin/status', [FormBuilderController::class, 'status'], ['cap:form-builder:manage', 'throttle:60,1']],
    ['GET', 'public/forms', [FormBuilderController::class, 'publicForms'], ['public', 'throttle:120,1']],
    ['GET', 'public/forms/{slug}', [FormBuilderController::class, 'publicForm'], ['public', 'throttle:120,1']],
    ['POST', 'public/forms/{slug}/submit', [FormBuilderController::class, 'submit'], ['public', 'throttle:10,1']],
];
