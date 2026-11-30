<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/SsoConfig.php';

/** Returns the live Hub roster, or null when the directory could not be reached. */
function takeoff_fetch_hub_user_directory(\Takeoff\Config\SsoConfig $config): ?array
{
    try {
        if (!function_exists('curl_init')) return null;
        $endpoint = rtrim($config->getHubBaseUrl(), '/') . '/api/takeoff/users';
        if (!\Takeoff\Config\SsoConfig::isHttpsUrl($endpoint)) return null;
        $request = curl_init($endpoint);
        curl_setopt_array($request, [
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => $config->getClientId(),
            CURLOPT_PASSWORD => $config->getClientSecret(),
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_TIMEOUT_MS => 2000,
        ]);
        $body = curl_exec($request);
        $status = curl_getinfo($request, CURLINFO_HTTP_CODE);
        curl_close($request);
        if ($status !== 200 || !is_string($body)) return null;
        $response = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($response['users'] ?? null) || !array_is_list($response['users'])) return null;
        $users = [];
        foreach ($response['users'] as $user) {
            if (!is_array($user) || !ctype_digit((string) ($user['id'] ?? ''))
                || !is_string($user['name'] ?? null) || trim($user['name']) === ''
                || !in_array($user['status'] ?? null, ['active', 'inactive', 'suspended'], true)) {
                return null;
            }
            $active = $user['status'] === 'active';
            $users[] = [
                'id' => (string) $user['id'], 'name' => trim($user['name']),
                'role' => $active ? '' : ucfirst($user['status']), 'disabled' => !$active,
            ];
        }
        return $users;
    } catch (Throwable) {
        return null;
    }
}
