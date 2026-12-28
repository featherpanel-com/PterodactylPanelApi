<?php

/*
 * This file is part of FeatherPanel.
 *
 * Copyright (C) 2025 MythicalSystems Studios
 * Copyright (C) 2025 FeatherPanel Contributors
 * Copyright (C) 2025 Cassian Gherman (aka NaysKutzu)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * See the LICENSE file or <https://www.gnu.org/licenses/>.
 */

namespace App\Addons\pterodactylpanelapi\controllers;

use App\Helpers\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Addons\pterodactylpanelapi\chat\PterodactylApiChat;
use App\Addons\pterodactylpanelapi\utils\DateTimePtero;
use App\Addons\pterodactylpanelapi\utils\PterodactylResponse;

class ApiKeysController
{
    /**
     * Length of the public part of a key ("ptlc_" plus 12 characters). The rest is secret.
     */
    private const IDENTIFIER_LENGTH = 17;

    public function index(Request $request): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Authentication required', 'AUTH_REQUIRED', 401);
        }

        $page = (int) $request->query->get('page', 1);
        $limit = (int) $request->query->get('limit', 10);
        $search = $request->query->get('search', '');

        $offset = ($page - 1) * $limit;
        $keys = PterodactylApiChat::getAll($search, $limit, $offset, $context['type'], $context['owner_id']);
        $total = PterodactylApiChat::getCount($search, $context['type'], $context['owner_id']);

        if ($this->wantsFractal($request)) {
            $data = [];
            foreach ($keys as $key) {
                $data[] = $this->fractalApiKey($key);
            }

            return ApiResponse::sendManualResponse([
                'object' => 'list',
                'data' => $data,
            ], 200);
        }

        $totalPages = (int) ceil($total / max(1, $limit));
        $from = $total === 0 ? 0 : (($page - 1) * $limit + 1);
        $to = $total === 0 ? 0 : min($from + $limit - 1, $total);

        return ApiResponse::success([
            'keys' => array_map(fn (array $key): array => $this->panelKey($key, $context), $keys),
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total_records' => $total,
                'total_pages' => $totalPages,
                'has_next' => $page < $totalPages,
                'has_prev' => $page > 1,
                'from' => $from,
                'to' => $to,
            ],
            'search' => [
                'query' => $search,
                'has_results' => count($keys) > 0,
            ],
            'context' => [
                'type' => $context['type'],
                'scope' => $context['scope'],
            ],
        ], 'API keys fetched successfully', 200);
    }

    public function show(Request $request, int $id): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Authentication required', 'AUTH_REQUIRED', 401);
        }

        $key = PterodactylApiChat::getById($id);
        $response = $this->ensureAccessible($key, $context);
        if ($response !== null) {
            return $response;
        }

        return ApiResponse::success(['key' => $this->panelKey($key, $context)], 'API key fetched successfully', 200);
    }

    public function create(Request $request): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Authentication required', 'AUTH_REQUIRED', 401);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            $data = [];
        }
        if (json_last_error() !== JSON_ERROR_NONE && $request->getContent() !== '') {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }

        $actor = $context['user'];
        $actorId = is_array($actor) && isset($actor['id']) ? (int) $actor['id'] : null;

        if ($context['owner_id'] !== null) {
            $createdBy = $context['owner_id'];
        } else {
            $createdBy = isset($data['created_by']) ? (int) $data['created_by'] : $actorId;
        }

        if ($createdBy === null) {
            return ApiResponse::error('created_by is required', 'MISSING_REQUIRED_FIELDS', 400);
        }
        $createdBy = (int) $createdBy;
        if ($createdBy <= 0) {
            return ApiResponse::error('created_by must be a positive integer', 'INVALID_DATA_TYPE', 400);
        }

        // Pterodactyl Client API: { description, allowed_ips } — generate the secret.
        if ($this->wantsFractal($request)) {
            $description = $data['description'] ?? $data['name'] ?? 'API Key';
            if (!is_string($description) || trim($description) === '') {
                return PterodactylResponse::error('ValidationException', 422, 'A description is required.');
            }
            $fullKey = $this->generateClientKey();
            $id = PterodactylApiChat::create([
                'name' => trim($description),
                'key' => $fullKey,
                'type' => 'client',
                'last_used' => null,
                'created_by' => $createdBy,
            ]);
            if (!$id) {
                return PterodactylResponse::error('DisplayException', 500, 'Failed to create API key.');
            }
            $key = PterodactylApiChat::getById($id);

            return ApiResponse::sendManualResponse([
                'object' => 'api_key',
                'attributes' => $this->fractalApiKeyAttributes($key, []),
                'meta' => [
                    'secret_token' => substr($fullKey, self::IDENTIFIER_LENGTH),
                ],
            ], 200);
        }

        // Client keys are generated here unless the caller supplies its own value.
        if ($context['type'] === 'client' && !isset($data['key'])) {
            $data['key'] = $this->generateClientKey();
        }

        $required = ['name', 'key'];
        $missing = [];
        foreach ($required as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                $missing[] = $field;
            }
        }
        if (!empty($missing)) {
            return ApiResponse::error('Missing required fields: ' . implode(', ', $missing), 'MISSING_REQUIRED_FIELDS', 400);
        }
        if (!is_string($data['name'])) {
            return ApiResponse::error('Name must be a string', 'INVALID_DATA_TYPE', 400);
        }
        if (!is_string($data['key'])) {
            return ApiResponse::error('Key must be a string', 'INVALID_DATA_TYPE', 400);
        }
        if (isset($data['last_used']) && !empty($data['last_used'])) {
            $ts = strtotime($data['last_used']);
            if ($ts === false) {
                return ApiResponse::error('Invalid datetime for last_used', 'INVALID_DATA_TYPE', 400);
            }
            $data['last_used'] = date('Y-m-d H:i:s', $ts);
        }

        $insertData = [
            'name' => $data['name'],
            'key' => $data['key'],
            'type' => $context['type'],
            'last_used' => $data['last_used'] ?? null,
            'created_by' => $createdBy,
        ];

        $id = PterodactylApiChat::create($insertData);
        if (!$id) {
            return ApiResponse::error('Failed to create API key', 'API_KEY_CREATE_FAILED', 400);
        }

        $key = PterodactylApiChat::getById($id);

        return ApiResponse::success(['key' => $key], 'API key created successfully', 201);
    }

    public function update(Request $request, int $id): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Authentication required', 'AUTH_REQUIRED', 401);
        }

        $existing = PterodactylApiChat::getById($id);
        $response = $this->ensureAccessible($existing, $context);
        if ($response !== null) {
            return $response;
        }

        $data = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return ApiResponse::error('Invalid JSON in request body', 'INVALID_JSON', 400);
        }
        if (empty($data)) {
            return ApiResponse::error('No data provided', 'NO_DATA_PROVIDED', 400);
        }
        $update = [];
        if (isset($data['name'])) {
            if (!is_string($data['name'])) {
                return ApiResponse::error('Name must be a string', 'INVALID_DATA_TYPE', 400);
            }
            $update['name'] = $data['name'];
        }
        if (isset($data['key'])) {
            if (!is_string($data['key'])) {
                return ApiResponse::error('Key must be a string', 'INVALID_DATA_TYPE', 400);
            }
            $update['key'] = $data['key'];
        }
        if (isset($data['last_used'])) {
            if (!empty($data['last_used'])) {
                $ts = strtotime($data['last_used']);
                if ($ts === false) {
                    return ApiResponse::error('Invalid datetime for last_used', 'INVALID_DATA_TYPE', 400);
                }
                $update['last_used'] = date('Y-m-d H:i:s', $ts);
            } else {
                $update['last_used'] = null;
            }
        }
        $ok = PterodactylApiChat::update($id, $update);
        if (!$ok) {
            return ApiResponse::error('Failed to update API key', 'API_KEY_UPDATE_FAILED', 400);
        }
        $key = PterodactylApiChat::getById($id);

        return ApiResponse::success(['key' => $this->panelKey($key, $context)], 'API key updated successfully', 200);
    }

    public function delete(Request $request, int|string $id): Response
    {
        try {
            $context = $this->resolveContext($request);
        } catch (\RuntimeException $e) {
            return ApiResponse::error('Authentication required', 'AUTH_REQUIRED', 401);
        }

        $existing = $this->findKey($id, $context['owner_id']);
        $response = $this->ensureAccessible($existing, $context);
        if ($response !== null) {
            return $response;
        }
        $ok = PterodactylApiChat::delete((int) $existing['id']);
        if (!$ok) {
            return ApiResponse::error('Failed to delete API key', 'API_KEY_DELETE_FAILED', 400);
        }

        if ($this->wantsFractal($request)) {
            return new Response('', 204);
        }

        return ApiResponse::success([], 'API key deleted successfully', 200);
    }

    /**
     * Only the public Pterodactyl routes answer in Fractal format. The panel's own
     * key manager uses the same client scope but expects the FeatherPanel envelope.
     */
    private function wantsFractal(Request $request): bool
    {
        return $request->attributes->get('pterodactyl_api_response_format') === 'fractal';
    }

    private function generateClientKey(): string
    {
        return 'ptlc_' . bin2hex(random_bytes(6)) . bin2hex(random_bytes(16));
    }

    /**
     * Client keys are shown in full only when created, so replace the value with a preview.
     */
    private function panelKey(array $key, array $context): array
    {
        if ($context['type'] !== 'client') {
            return $key;
        }

        $full = (string) ($key['key'] ?? '');
        unset($key['key']);
        $key['key_preview'] = strlen($full) > 16
            ? substr($full, 0, 9) . '••••' . substr($full, -4)
            : '••••';

        return $key;
    }

    private function findKey(int|string $idOrIdentifier, ?int $ownerId): ?array
    {
        if (is_numeric($idOrIdentifier)) {
            return PterodactylApiChat::getById((int) $idOrIdentifier);
        }

        $identifier = (string) $idOrIdentifier;
        $exact = PterodactylApiChat::getByKey($identifier);
        if ($exact !== null) {
            return $exact;
        }

        // Client delete uses the public identifier prefix (ptlc_xxxx...).
        if ($ownerId === null || strlen($identifier) !== self::IDENTIFIER_LENGTH) {
            return null;
        }

        return PterodactylApiChat::getByIdentifier($identifier, $ownerId);
    }

    private function fractalApiKey(array $key): array
    {
        return [
            'object' => 'api_key',
            'attributes' => $this->fractalApiKeyAttributes($key),
        ];
    }

    private function fractalApiKeyAttributes(array $key, mixed $allowedIps = null): array
    {
        return [
            'identifier' => substr((string) ($key['key'] ?? ''), 0, self::IDENTIFIER_LENGTH),
            'description' => (string) ($key['name'] ?? ''),
            'allowed_ips' => $allowedIps,
            'last_used_at' => DateTimePtero::format($key['last_used'] ?? null),
            'created_at' => DateTimePtero::format($key['created_at'] ?? null) ?? DateTimePtero::format(gmdate('c')),
        ];
    }

    /**
     * Resolve the context (admin/global or client/self) for the incoming request.
     *
     * @throws \RuntimeException when authentication context is missing for client scope
     */
    private function resolveContext(Request $request): array
    {
        $type = $request->attributes->get('api_key_type');
        if ($type === null) {
            $type = $request->attributes->get('pterodactyl_api_key_type', 'admin');
        }
        if (!in_array($type, ['admin', 'client'], true)) {
            $type = 'admin';
        }

        $scope = $request->attributes->get('pterodactyl_api_key_scope');
        if ($scope === null) {
            $scope = $type === 'client' ? 'self' : 'global';
        }

        $user = $request->attributes->get('user');
        $ownerId = null;

        if ($scope === 'self') {
            if (!is_array($user) || !isset($user['id'])) {
                throw new \RuntimeException('AUTH_REQUIRED');
            }
            $ownerId = (int) $user['id'];
        }

        return [
            'type' => $type,
            'scope' => $scope,
            'owner_id' => $ownerId,
            'user' => is_array($user) ? $user : null,
        ];
    }

    private function forbidResponse(): Response
    {
        return ApiResponse::error('API key inaccessible in this context', 'API_KEY_FORBIDDEN', 403);
    }

    private function ensureAccessible(?array $key, array $context): ?Response
    {
        if ($key === null) {
            return ApiResponse::error('API key not found', 'API_KEY_NOT_FOUND', 404);
        }

        if (($key['deleted'] ?? 'false') === 'true') {
            return ApiResponse::error('API key not found', 'API_KEY_NOT_FOUND', 404);
        }

        if (($key['type'] ?? null) !== $context['type']) {
            // Legacy keys created before client type was stored correctly were saved as admin.
            if (
                $context['type'] === 'client'
                && ($key['type'] ?? null) === 'admin'
                && $context['owner_id'] !== null
                && (int) $key['created_by'] === $context['owner_id']
            ) {
                return null;
            }

            return $this->forbidResponse();
        }

        if ($context['owner_id'] !== null && (int) $key['created_by'] !== $context['owner_id']) {
            return $this->forbidResponse();
        }

        return null;
    }
}
