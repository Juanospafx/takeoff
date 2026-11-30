<?php
declare(strict_types=1);

function takeoff_store_user_display_name(PDO $pdo, int $userId, string $name): bool
{
    $name = trim($name);
    if ($userId <= 0 || $name === '' || preg_match('/^sso(?:_|[ -]+(?:admin|estimator|viewer|user)(?:$|\s))/i', $name)) {
        return false;
    }
    $statement = $pdo->prepare('UPDATE users SET display_name = ? WHERE id = ?');
    return $statement->execute([$name, $userId]);
}
