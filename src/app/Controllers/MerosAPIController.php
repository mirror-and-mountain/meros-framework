<?php

namespace MM\Meros\App\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MM\Meros\App\Models\Post;
use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Facades\Content\PostTypes;

class MerosAPIController {
    /**
     * Lists published posts of an authorized post type.
     *
     * @param Request $request The authenticated request.
     * @param string $postType The post type handle.
     * @return JsonResponse
     */
    public function index(Request $request, string $postType): JsonResponse {
        $type = PostTypes::get($postType, null, false);
        if (!($type instanceof PostType)) {
            return response()->json(['error' => 'Post type not found.'], 404);
        }
        if (!$this->canRead($request, $type->getHandle())) {
            return response()->json(['error' => 'Insufficient API key scope.'], 403);
        }

        $page = filter_var($request->query('page', 1), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $perPage = filter_var($request->query('per_page', 25), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 100],
        ]);
        if ($page === false || $perPage === false) {
            return response()->json(['error' => 'Invalid pagination parameters.'], 400);
        }

        $query = Post::where('post_type', $type->getHandle())
            ->where('post_status', 'publish')
            ->where('post_password', '');
        $total = (clone $query)->count();
        $totalPages = max(1, (int) ceil($total / $perPage));
        $posts = $page > $totalPages
            ? collect()
            : $query->orderBy('ID')->offset(($page - 1) * $perPage)->limit($perPage)->get(['ID']);

        return response()->json([
            'data' => $posts->map(
                fn (Post $post) => $type->inspect((int) $post->getKey(), true, true)
            )->all(),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => $totalPages,
            ],
        ]);
    }

    /**
     * Retrieves a published post if the key permits reading its post type.
     *
     * @param Request $request The authenticated request.
     * @param string $id The post ID.
     * @return JsonResponse
     */
    public function show(Request $request, string $id): JsonResponse {
        $postId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($postId === false) {
            return response()->json(['error' => 'Post not found.'], 404);
        }

        $post = Post::where('ID', $postId)
            ->where('post_status', 'publish')
            ->where('post_password', '')
            ->first();
        if (!($post instanceof Post)) {
            return response()->json(['error' => 'Post not found.'], 404);
        }

        $type = PostTypes::get($post->post_type, null, false);
        if (!($type instanceof PostType)) {
            return response()->json(['error' => 'Post type not found.'], 404);
        }
        if (!$this->canRead($request, $type->getHandle())) {
            return response()->json(['error' => 'Insufficient API key scope.'], 403);
        }

        return response()->json($type->inspect($postId, true, true));
    }

    /**
     * Checks whether the key permits reading the specified post type.
     *
     * @param Request $request The authenticated request.
     * @param string $postType The post type handle.
     * @return bool
     */
    private function canRead(Request $request, string $postType): bool {
        $scopes = $request->attributes->get('meros_api_scopes', []);
        return is_array($scopes) && in_array('read_' . $postType, $scopes, true);
    }
}
