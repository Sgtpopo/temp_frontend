<?php

class LocationService {
    private LocationRepository $locationRepository;

    public function __construct(PDO $connection) {
        $this->locationRepository = new LocationRepository($connection);
    }

    public function getAllLocations(): array {
        return $this->locationRepository->getAll();
    }

    public function getLocationById(int $id): array {
        $location = $this->locationRepository->getById($id);
        return RequestUtils::handleFindFailure($location) ?? $location;
    }

    public function createLocation(array $data): array {
        $name = $data['name'] ?? null;

        if (!is_string($name) || trim($name) === '') {
            http_response_code(400);
            return ['message' => 'A location name is required.'];
        }

        if (mb_strlen($name) > 255) {
            http_response_code(400);
            return ['message' => 'The location name is too long (max: 255 characters).'];
        }

        $location = $this->locationRepository->create(trim($name));

        if (!$location) {
            return RequestUtils::handleCreateFailure(false);
        }

        http_response_code(201);
        return [
            'message' => 'Location created successfully.',
            'location' => $location
        ];
    }
}
