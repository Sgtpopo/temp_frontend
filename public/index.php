<?php

require_once __DIR__ . '/../src/utils/securityUtils.php';
require_once __DIR__ . '/../src/utils/sessionUtils.php';

SecurityUtils::applyRuntimeHardening();
header('Content-Type: application/json');
SecurityUtils::applyApiHeaders();

require_once __DIR__ . '/../src/db/db.php';
require_once __DIR__ . '/../src/utils/integrationConfig.php';
require_once __DIR__ . '/../src/utils/requestUtils.php';

require_once __DIR__ . '/../src/integrations/textbeeClient.php';
require_once __DIR__ . '/../src/integrations/emailJSClient.php';
require_once __DIR__ . '/../src/integrations/semanticMatchException.php';
require_once __DIR__ . '/../src/integrations/semanticMatchClient.php';

require_once __DIR__ . '/../src/controllers/publicController.php';
require_once __DIR__ . '/../src/controllers/adminController.php';

require_once __DIR__ . '/../src/services/itemService.php';
require_once __DIR__ . '/../src/services/searchService.php';
require_once __DIR__ . '/../src/services/categoryService.php';
require_once __DIR__ . '/../src/services/locationService.php';
require_once __DIR__ . '/../src/services/smsService.php';
require_once __DIR__ . '/../src/services/emailService.php';
require_once __DIR__ . '/../src/services/lostReportService.php';
require_once __DIR__ . '/../src/services/claimService.php';
require_once __DIR__ . '/../src/services/claimEvidenceService.php';
require_once __DIR__ . '/../src/services/potentialMatchService.php';
require_once __DIR__ . '/../src/services/imageService.php';
require_once __DIR__ . '/../src/services/adminService.php';
require_once __DIR__ . '/../src/services/settingService.php';
require_once __DIR__ . '/../src/services/userService.php';
require_once __DIR__ . '/../src/services/passwordResetService.php';
require_once __DIR__ . '/../src/services/notificationService.php';
require_once __DIR__ . '/../src/services/accountReviewService.php';

require_once __DIR__ . '/../src/repositories/itemRepository.php';
require_once __DIR__ . '/../src/repositories/categoryRepository.php';
require_once __DIR__ . '/../src/repositories/locationRepository.php';
require_once __DIR__ . '/../src/repositories/lostReportRepository.php';
require_once __DIR__ . '/../src/repositories/claimRepository.php';
require_once __DIR__ . '/../src/repositories/claimEvidenceRepository.php';
require_once __DIR__ . '/../src/repositories/potentialMatchRepository.php';
require_once __DIR__ . '/../src/repositories/imageRepository.php';
require_once __DIR__ . '/../src/repositories/adminRepository.php';
require_once __DIR__ . '/../src/repositories/settingRepository.php';
require_once __DIR__ . '/../src/repositories/userRepository.php';
require_once __DIR__ . '/../src/repositories/passwordResetRepository.php';
require_once __DIR__ . '/../src/repositories/notificationRepository.php';

require_once __DIR__ . '/../src/entities/admin.php';
require_once __DIR__ . '/../src/entities/user.php';
require_once __DIR__ . '/../src/entities/item.php';
require_once __DIR__ . '/../src/entities/lostReport.php';
require_once __DIR__ . '/../src/entities/claim.php';
require_once __DIR__ . '/../src/entities/claimEvidence.php';

$controller = null;
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = $_SERVER['REQUEST_URI'] ?? '/';
$cleanPath = parse_url($path, PHP_URL_PATH) ?: $path;

$isAdminRoute = str_starts_with($cleanPath, '/api/admin/');
$isPublicRoute = str_starts_with($cleanPath, '/api/public/');

if ($isAdminRoute && !SecurityUtils::isAllowedAdminClient()) {
    http_response_code(404);
    echo json_encode(['error' => 'Endpoint not found']);
    exit;
}

if (!$isAdminRoute && !$isPublicRoute) {
    http_response_code(404);
    echo json_encode(['error' => 'Endpoint not found']);
    exit;
}

if ($method === 'GET' && $cleanPath === '/api/public/auth/csrf') {
    echo json_encode(['csrf_token' => SessionUtils::getCsrfToken('public')]);
    exit;
}

if ($method === 'GET' && $cleanPath === '/api/admin/auth/csrf') {
    echo json_encode(['csrf_token' => SessionUtils::getCsrfToken('admin')]);
    exit;
}

$scope = $isAdminRoute ? 'admin' : 'public';
$csrfError = SecurityUtils::enforceOriginAndCsrf($method, $scope);
if ($csrfError !== null) {
    echo json_encode($csrfError);
    exit;
}

$rateLimits = [
    'POST /api/public/auth/login' => ['public_login', 10, 300],
    'POST /api/admin/auth/login' => ['admin_login', 6, 300],
    'POST /api/public/auth/forgot-password' => ['public_forgot', 5, 600],
    'POST /api/public/auth/reset-password' => ['public_reset', 6, 600],
    'POST /api/public/auth/register' => ['public_register', 5, 600],
];
$routeKey = "$method $cleanPath";
if (isset($rateLimits[$routeKey])) {
    [$bucket, $limit, $window] = $rateLimits[$routeKey];
    $rlError = SecurityUtils::enforceRateLimit($bucket, $limit, $window);
    if ($rlError !== null) {
        echo json_encode($rlError);
        exit;
    }
}

try {
    if ($isAdminRoute) {
        $controller = new AdminController(Connection::getAdminConnection());
    }

    if ($isPublicRoute) {
        $controller = new PublicController(Connection::getPublicConnection());
    }
} catch (PDOException $e) {
    error_log('[db] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed']);
    exit;
}

try {
    $controller->handleRequest($method, $path);
} catch (SemanticMatchException $e) {
    error_log('[semantic] ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['message' => 'Matching service is unavailable. Please try again shortly.']);
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Database operation failed']);
} catch (Throwable $e) {
    error_log('[unhandled] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'An unexpected server error occurred.']);
}
