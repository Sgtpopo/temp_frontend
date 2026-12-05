<?php

class PublicController {
    private CategoryService $categoryService;
    private ItemService $itemService;
    private SearchService $searchService;
    private LostReportService $lostReportService;
    private ClaimService $claimService;
    private PotentialMatchService $potentialMatchService;
    private ImageService $imageService;
    private LocationService $locationService;
    private UserService $userService;
    private PasswordResetService $passwordResetService;
    private NotificationService $notificationService;
    private PDO $connection;

    public function __construct(PDO $connection) {
        $this->connection = $connection;
        $this->categoryService = new CategoryService($connection);
        $this->itemService = new ItemService($connection);
        $this->searchService = new SearchService($connection);
        $this->lostReportService = new LostReportService($connection);
        $this->claimService = new ClaimService($connection);
        $this->potentialMatchService = new PotentialMatchService($connection);
        $this->imageService = new ImageService($connection);
        $this->locationService = new LocationService($connection);
        $this->userService = new UserService($connection);
        $this->passwordResetService = new PasswordResetService($connection);
        $this->notificationService = new NotificationService($connection);
    }

    public function handleRequest(string $method, string $path): void{
        // Ignore query parameters when matching routes.
        $query = parse_url($path, PHP_URL_QUERY) ?? '';
        $path = parse_url($path, PHP_URL_PATH) ?: $path;   


        // Auth endpoints-------------------------------------
        if ($method === 'POST' && $path === '/api/public/auth/register') {
            echo json_encode($this->userService->register(
                RequestUtils::getRequestData(),
                $this->getUpload('student_id') ?: $this->getUpload('student_id_image')
            ));
            return;
        }

        if ($method === 'POST' && $path === '/api/public/auth/forgot-password') {
            echo json_encode($this->passwordResetService->requestReset(RequestUtils::getRequestBody()));
            return;
        }

        if ($method === 'POST' && $path === '/api/public/auth/reset-password') {
            echo json_encode($this->passwordResetService->resetPassword(RequestUtils::getRequestBody()));
            return;
        }

        if ($method === 'POST' && $path === '/api/public/auth/login') {
            echo json_encode($this->userService->login(RequestUtils::getRequestBody()));
            return;
        }

        if ($method === 'POST' && $path === '/api/public/auth/logout') {
            echo json_encode($this->userService->logout());
            return;
        }

        if ($method === 'GET' && $path === '/api/public/auth/me') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->userService->getProfile(SessionUtils::currentUserId()));
            return;
        }

        if ($method === 'PATCH' && $path === '/api/public/auth/profile') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->userService->updateProfile(
                SessionUtils::currentUserId(),
                RequestUtils::getRequestBody()
            ));
            return;
        }

        if ($method === 'POST' && $path === '/api/public/auth/student-id') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->userService->uploadStudentId(
                SessionUtils::currentUserId(),
                $this->getUpload('student_id') ?: $this->getUpload('student_id_image')
            ));
            return;
        }

        if ($method === 'GET' && $path === '/api/public/auth/student-id') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $studentIdImage = $this->userService->getStudentIdImage(SessionUtils::currentUserId());

            if (!$studentIdImage) {
                http_response_code(404);
                echo json_encode(['message' => 'Student ID image not found.']);
                return;
            }

            $image = $this->imageService->getImageFileByStorageKey(
                $studentIdImage['storage_key'],
                $studentIdImage['mime_type']
            );

            $this->sendImageResponse($image, 'private');
            return;
        }


        // Lost report endpoints-------------------------------------
        if ($method === 'POST' && $path === '/api/public/lost-reports/add') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->lostReportService->createLostReport(
                RequestUtils::getRequestData(),
                $this->getUpload('images'),
                SessionUtils::currentUserId()
            ));
            return;
        }

        if ($method === 'GET' && $path === '/api/public/lost-reports') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->lostReportService->getMyLostReports(SessionUtils::currentUserId()));
            return;
        }

        if ($method === 'GET' && preg_match('#^/api/public/lost-reports/([0-9]+)$#', $path, $reportRoute)) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->lostReportService->getMyLostReportById(
                (int) $reportRoute[1],
                SessionUtils::currentUserId()
            ));
            return;
        }

        if ($method === 'PATCH' && preg_match('#^/api/public/lost-reports/([0-9]+)/cancel$#', $path, $cancelRoute)) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->lostReportService->cancelLostReportById(
                (int) $cancelRoute[1],
                SessionUtils::currentUserId()
            ));
            return;
        }


        //Potential match endpoints-------------------------------------
        if ($method === 'GET' && preg_match('#^/api/public/lost-reports/([0-9]+)/matches$#', $path, $matchesRoute)) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->potentialMatchService->getPotentialMatchesByReportId(
                (int) $matchesRoute[1],
                SessionUtils::currentUserId(),
                'public'
            ));
            return;
        }

        if ($method === 'DELETE' && preg_match('#^/api/public/lost-reports/([0-9]+)/matches/([0-9]+)$#', $path, $matchRoute)) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $result = $this->potentialMatchService->deleteByReportIdAndMatchId(
                (int) $matchRoute[1],
                (int) $matchRoute[2],
                SessionUtils::currentUserId()
            );

            if (isset($result['message']) && $result['message'] === 'Potential match not found.') {
                http_response_code(404);
            }

            echo json_encode($result);
            return;
        }


        // Claim endpoints-------------------------------------
        if ($method === 'GET' && $path === '/api/public/claims/evidence-questions') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->claimService->getEvidenceQuestions());
            return;
        }

        if ($method === 'GET' && $path === '/api/public/claims') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->claimService->getMyClaims(SessionUtils::currentUserId()));
            return;
        }

        if ($method === 'POST' && $path === '/api/public/claims/add') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->claimService->createClaim(
                RequestUtils::getRequestData(),
                $this->getUpload('images'),
                $this->getUpload('evidence_images'),
                SessionUtils::currentUserId()
            ));
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/public/claims/images/')) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $imageId = (int) str_replace('/api/public/claims/images/', '', $path);
            $image = $this->claimService->getClaimImageFile($imageId, SessionUtils::currentUserId());
            $this->sendImageResponse($image, 'private');
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/public/claims/evidence-images/')) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $imageId = (int) str_replace('/api/public/claims/evidence-images/', '', $path);
            $image = $this->claimService->getEvidenceImageFile($imageId, SessionUtils::currentUserId());
            $this->sendImageResponse($image, 'private');
            return;
        }

        if ($method === 'GET' && preg_match('#^/api/public/claims/([0-9]+)$#', $path, $claimRoute)) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $claim = $this->claimService->getClaimById(
                (int) $claimRoute[1],
                'public',
                SessionUtils::currentUserId()
            );

            if (isset($claim['item_id'])) {
                $claim['claimed_item'] = $this->itemService->getItemById((int) $claim['item_id'], 'public');
            }

            echo json_encode($claim);
            return;
        }


        // Notification endpoints-------------------------------------
        if ($method === 'GET' && $path === '/api/public/notifications') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            parse_str($query, $filters);
            echo json_encode($this->notificationService->getNotifications(
                SessionUtils::currentUserId(),
                $filters['status'] ?? null
            ));
            return;
        }

        if ($method === 'GET' && $path === '/api/public/notifications/unread-count') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->notificationService->getUnreadCount(SessionUtils::currentUserId()));
            return;
        }

        if ($method === 'PATCH' && $path === '/api/public/notifications/read-all') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->notificationService->markAllRead(SessionUtils::currentUserId()));
            return;
        }

        if ($method === 'PATCH' && preg_match('#^/api/public/notifications/read/([0-9]+)$#', $path, $notificationRoute)) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->notificationService->markRead(
                (int) $notificationRoute[1],
                SessionUtils::currentUserId()
            ));
            return;
        }


        // Miscellaneous public endpoints-------------------------------------
        if ($method === 'GET' && $path === '/api/public/items') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->itemService->getAllUnclaimedItems());
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/public/items/images/')) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $imageId = (int) str_replace('/api/public/items/images/', '', $path);
            $this->sendImage('items', $imageId);
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/public/lost-reports/images/')) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $imageId = (int) str_replace('/api/public/lost-reports/images/', '', $path);
            $image = $this->lostReportService->getLostReportImageFile($imageId, SessionUtils::currentUserId());
            $this->sendImageResponse($image, 'private');
            return;
        }

        if ($method === 'GET' && $path === '/api/public/items/search') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $filters = [];
            parse_str($query, $filters);
            echo json_encode($this->searchService->searchItems($filters));
            return;
        }

        if ($method === 'GET' && $path === '/api/public/categories') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->categoryService->getAllCategories());
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/public/categories/')) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $id = (int) str_replace('/api/public/categories/', '', $path);
            echo json_encode($this->categoryService->getCategoryById($id));
            return;
        }

        if ($method === 'GET' && $path === '/api/public/locations') {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            echo json_encode($this->locationService->getAllLocations());
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/public/locations/')) {
            $authError = $this->requireStudent();
            if ($authError) {
                echo json_encode($authError);
                return;
            }

            $id = (int) str_replace('/api/public/locations/', '', $path);
            echo json_encode($this->locationService->getLocationById($id));
            return;
        }

        http_response_code(404);
        echo json_encode(['error' => 'Public endpoint not found']);
    }

    private function requireStudent(): ?array {
        return $this->userService->requireApprovedStudent();
    }

    private function sendImage(string $entityType, int $imageId): void {
        $image = $this->imageService->getImageFile($entityType, $imageId);
        $this->sendImageResponse($image, 'private');
    }

    private function sendImageResponse(array|false $image, string $cacheType): void {
        if (!$image) {
            http_response_code(404);
            echo json_encode(['message' => 'Image not found.']);
            return;
        }

        header('Content-Type: ' . $image['mime_type']);
        header('Content-Length: ' . filesize($image['file_path']));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: ' . ($cacheType === 'public' ? 'public' : 'private') . ', max-age=86400');
        readfile($image['file_path']);
    }

    private function getUpload(string $field): array {
        return $_FILES[$field] ?? [];
    }
}
