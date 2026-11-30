<?php

namespace MM\Meros\App\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

use MM\Meros\App\Models\Post;
use MM\Meros\App\Content\Form as FormPostType;
use MM\Meros\Contracts\Features\Content\PostType;
use MM\Meros\Facades\Content\PostTypes;
use MM\Meros\Support\MerosAPIWriter;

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

        if (!($type instanceof PostType) || !$type->isShownInMerosRest()) {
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

        if (!($type instanceof PostType) || !$type->isShownInMerosRest()) {
            return response()->json(['error' => 'Post type not found.'], 404);
        }

        if (!$this->canRead($request, $type->getHandle())) {
            return response()->json(['error' => 'Insufficient API key scope.'], 403);
        }

        return response()->json($type->inspect($postId, true, true));
    }

    /**
     * Creates a post using the matching write scope.
     *
     * @param Request $request The authenticated JSON request.
     * @param string $postType The post type handle.
     * @return JsonResponse
     */
    public function store(Request $request, string $postType): JsonResponse {
        $type = PostTypes::get($postType, null, false);

        if (!($type instanceof PostType) || !$type->isShownInMerosRest()) {
            return response()->json(['error' => 'Post type not found.'], 404);
        }

        return $this->write($request, $type);
    }

    /**
     * Updates an ordinary post using its post type's write scope.
     *
     * @param Request $request The authenticated JSON request.
     * @param string $id The post ID.
     * @return JsonResponse
     */
    public function update(Request $request, string $id): JsonResponse {
        $postId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $post = $postId === false ? null : Post::where('ID', $postId)->whereIn('post_status', ['draft', 'pending', 'publish', 'private'])->first();
        $type = $post instanceof Post ? PostTypes::get($post->post_type, null, false) : null;

        if (!($type instanceof PostType) || !$type->isShownInMerosRest()) {
            return response()->json(['error' => 'Post not found.'], 404);
        }

        if ($type instanceof FormPostType && $post->post_name === 'f') {
            return response()->json(['error' => 'This theme-provided form is read-only.'], 403);
        }

        return $this->write($request, $type, $postId);
    }

    /**
     * Validates and saves JSON without treating a write scope as a read scope.
     *
     * @param Request $request The request.
     * @param PostType $type The exposed post type.
     * @param int|null $postId The existing ID, or null for creation.
     * @return JsonResponse
     */
    private function write(Request $request, PostType $type, ?int $postId = null): JsonResponse {
        $scopes = $request->attributes->get('meros_api_scopes', []);

        if (!is_array($scopes) || !in_array('write_' . $type->getHandle(), $scopes, true)) {
            return response()->json(['error' => 'Insufficient API key scope.'], 403);
        }

        if (!$request->isJson()) {
            return response()->json(['error' => 'A JSON request body is required.'], 415);
        }

        try {
            $payload = json_decode($request->getContent(), false, 128, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            return response()->json(['error' => 'Invalid JSON request body.'], 400);
        }

        if (!($payload instanceof \stdClass) || get_object_vars($payload) === []) {
            return response()->json(['error' => 'The request body must be a non-empty JSON object.'], 400);
        }

        try {
            $writer = app(MerosAPIWriter::class);
            $writer->validate($type, $payload, $postId);
            $savedId = $writer->save($type, $payload, $postId);

            return response()->json($type->inspect($savedId, true, true), $postId === null ? 201 : 200);
        } catch (ValidationException $exception) {
            return response()->json(['error' => 'Validation failed.', 'errors' => $exception->errors()], 422);
        } catch (\Throwable $exception) {
            Log::channel('meros-api')->error('Meros API write failed.', [
                'exception_type' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return response()->json(['error' => 'The post could not be saved. Check the API log and schema cache.'], 500);
        }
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
