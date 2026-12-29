<?php

namespace App\Services;

use App\Models\User;

final class UnifiedCrmViews
{
    private static function privateToOther(array $view, User $actor): bool
    {
        return ($view['access'] ?? null) === 'personal' && $view['ownerId'] !== $actor->id;
    }

    public static function visible(array $payload, User $actor): array
    {
        foreach ($payload['contactViews'] ?? [] as $scope => $model) {
            $views = array_filter($model['views'] ?? [], fn ($v) => !self::privateToOther($v, $actor));
            $payload['contactViews'][$scope] = ['views' => array_values($views)];
        }

        return $payload;
    }

    // Clients submit a workspace snapshot. Preserve private rows omitted from their snapshot.
    public static function merge(array $previous, array $incoming, User $actor): array
    {
        $result = [];
        foreach (array_unique([...array_keys($previous), ...array_keys($incoming)]) as $scope) {
            $old = array_column($previous[$scope]['views'] ?? [], null, 'id');
            $views = [];
            foreach ($incoming[$scope]['views'] ?? [] as $view) {
                $id = $view['id'];
                abort_if(isset($views[$id]) || str_starts_with($id, 'queue-') || str_starts_with($id, 'starter-'), 422);
                $before = $old[$id] ?? null;
                if ($before) {
                    abort_if(self::privateToOther($before, $actor), 403);
                    $mode = $before['access'] ?? null;
                    if ($mode) {
                        abort_if(($view['ownerId'] ?? null) !== $before['ownerId']
                            || ($view['ownerName'] ?? null) !== $before['ownerName']
                            || !isset($view['access']), 403);
                        if ($view['access'] !== $mode) {
                            abort_unless($before['ownerId'] === $actor->id, 403);
                        }
                        if ($mode === 'locked' || $view['access'] === 'locked') {
                            $expected = $before;
                            if ($mode === 'locked') {
                                abort_unless(in_array($view['access'], ['shared', 'locked'], true), 403);
                            }
                            $expected['access'] = $view['access'];
                            abort_unless($expected === $view, 403, 'Unlock the view before changing it.');
                        }
                    } elseif (isset($view['access'])) {
                        // Existing layouts have no reliable creator. Only publish explicitly.
                        abort_unless($view['access'] === 'shared', 403);
                    }
                } else {
                    abort_unless(isset($view['access']) || in_array($id, ['new', 'follow'], true), 422);
                }
                if (!isset($before['access'])) {
                    if (isset($view['access'])) {
                        $view['ownerId'] = $actor->id;
                        $view['ownerName'] = $actor->name;
                    } else {
                        unset($view['ownerId'], $view['ownerName']);
                    }
                }
                $views[$id] = $view;
            }
            foreach (array_diff_key($old, $views) as $id => $view) {
                if (self::privateToOther($view, $actor)) {
                    $views[$id] = $view;
                } elseif (isset($view['access'])) {
                    abort_if($view['access'] === 'locked' || $view['ownerId'] !== $actor->id, 403);
                }
            }
            $result[$scope] = ['views' => array_values($views)];
        }

        return $result;
    }
}
