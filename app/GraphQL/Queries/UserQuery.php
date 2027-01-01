<?php

namespace App\GraphQL\Queries;

use App\Models\User;
use GraphQL\Error\Error;

class UserQuery
{
    public function users($_, array $args): array
    {
        if (! auth('api')->user()->managesUsers()) {
            throw new Error('Anda tidak berhak mengelola pengguna.');
        }

        $query = User::query();
        if (! empty($args['role'])) {
            $query->where('role', $args['role']);
        }
        if (($search = trim($args['search'] ?? '')) !== '') {
            $query->where(fn ($q) => $q->whereLike('username', "%{$search}%")->orWhereLike('email', "%{$search}%"));
        }

        $page = $query->orderBy('username')
            ->paginate(min(max($args['first'] ?? 15, 1), 100), ['*'], 'page', max($args['page'] ?? 1, 1));

        return [
            'data' => $page->items(),
            'total' => $page->total(),
            'currentPage' => $page->currentPage(),
            'lastPage' => $page->lastPage(),
        ];
    }

    public function manageable(User $user): bool
    {
        return auth('api')->user()->canManage($user);
    }
}
