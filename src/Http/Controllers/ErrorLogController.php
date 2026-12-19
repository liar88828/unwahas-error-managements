<?php

namespace Unwahas\ErrorRedirect\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Unwahas\ErrorRedirect\Models\ErrorLog;
use Unwahas\ErrorRedirect\Support\FirebaseNotifier;

class ErrorLogController
{
    private function requestedAppName(Request $request): ?string
    {
        $appName = $request->header('X-App-Name') ?? $request->query('app');

        return is_string($appName) && trim($appName) !== '' ? trim($appName) : null;
    }

    public function ping(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'status' => 'ok',
            'app' => $this->requestedAppName($request) ?? config('app.name'),
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $appName = $this->requestedAppName($request);
        $default = (int) config('error-redirect.api.per_page', 5);
        $maximum = max(1, (int) config('error-redirect.api.max_per_page', 100));
        $perPage = min(max(1, $request->integer('per_page', $default)), $maximum);

        return response()->json(
            ErrorLog::query()
                ->when($appName !== null, fn ($query) => $query->where('app', $appName))
                ->select(['id', 'app', 'class', 'message', 'file', 'line', 'url', 'method', 'count', 'resolved_at', 'created_at'])
                ->latest('id')
                ->paginate($perPage),
        );
    }

    public function newSince(Request $request): JsonResponse
    {
        $appName = $this->requestedAppName($request);

       
        return response()->json(
            ErrorLog::query()
                ->when($appName !== null, fn ($query) => $query->where('app', $appName))
                ->where('id', '>', $request->integer('after_id'))
                ->orderBy('id')
                ->limit(20)
                ->get(['id', 'app', 'class', 'message', 'count', 'resolved_at', 'created_at']),
        );
    }

    public function latestId(Request $request): JsonResponse
    {
        $appName = $this->requestedAppName($request);

        return response()->json([
            'id' => (int) ErrorLog::query()
                ->when($appName !== null, fn ($query) => $query->where('app', $appName))
                ->max('id'),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json(ErrorLog::query()->findOrFail($id));
    }

    public function resolve(int $id): JsonResponse
    {
        $errorLog = ErrorLog::query()->findOrFail($id);
        $errorLog->resolved_at = $errorLog->resolved_at === null ? now() : null;
        $errorLog->save();

        return response()->json($errorLog->refresh());
    }

    public function destroy(int $id): Response
    {
        ErrorLog::query()->findOrFail($id)->delete();

        return response()->noContent();
    }

    public function notificationCount(Request $request): JsonResponse
    {
        $appName = $this->requestedAppName($request);
        $unresolved = ErrorLog::query()
            ->when($appName !== null, fn ($query) => $query->where('app', $appName))
            ->whereNull('resolved_at');
        $latest = (clone $unresolved)->latest('id')->first(['id', 'class', 'app', 'message']);

        return response()->json([
            'count' => (clone $unresolved)->count(),
            'latest' => $latest,
        ]);
    }

    public function firebaseStatus(): JsonResponse
    {
        return response()->json(FirebaseNotifier::status());
    }

    public function firebaseTest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['nullable', 'string'],
            'topic' => ['nullable', 'string'],
            'title' => ['nullable', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = FirebaseNotifier::sendTestNotification(
            token: $validated['token'] ?? null,
            topic: $validated['topic'] ?? null,
            message: $validated['message'] ?? 'Test Firebase notification from Error Redirect',
            title: $validated['title'] ?? null,
        );

        return response()->json($result, $result['sent'] ? 200 : 422);
    }
}
