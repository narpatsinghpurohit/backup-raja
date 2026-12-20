<?php

namespace App\Services;

use App\Models\User;

/**
 * Gives every user their own part of the server's disks. They see paths below it, connections store the full one.
 */
class UserStorageFolder
{
    public static function root(User $user): string
    {
        return "users/{$user->id}";
    }

    /**
     * @param  ?string  $current  the full path a connection already has, which it may keep wherever that is
     */
    public static function toStored(User $user, string $path, ?string $current = null): string
    {
        $path = trim($path, '/');

        // Checked here because users/5/../6 would end up in the folder of somebody else
        if (preg_match('#(^|/)\.{1,2}(/|$)|[\\\\\x00]#', $path)) {
            throw new \InvalidArgumentException('The storage path is not valid.');
        }

        if ($current !== null && in_array($path, [trim($current, '/'), self::toShown($user, $current)], true)) {
            return $current;
        }

        return self::isBelow(self::root($user), $path) ? $path : rtrim(self::root($user)."/{$path}", '/');
    }

    public static function toShown(User $user, string $path): string
    {
        $path = trim($path, '/');
        $root = self::root($user);

        return self::isBelow($root, $path) ? ltrim(substr($path, strlen($root)), '/') : $path;
    }

    private static function isBelow(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, "{$root}/");
    }
}
