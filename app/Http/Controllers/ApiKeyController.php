<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\ApiKeyProvider;
use App\Exceptions\InvalidApiKeyException;
use App\Http\Requests\StoreApiKeyRequest;
use App\Http\Resources\ApiKeyResource;
use App\Models\ApiKey;
use App\Services\ApiKeyValidator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ApiKeyController extends Controller
{
    public function __construct(
        private readonly ApiKeyValidator $validator,
    ) {}

    /**
     * Store or update an API key for a provider.
     */
    public function store(StoreApiKeyRequest $request): JsonResponse
    {
        $this->authorize('create', ApiKey::class);

        $validated = $request->validated();
        $provider = ApiKeyProvider::from($validated['provider']);

        $isValid = $this->validator->validate($provider->value, $validated['key']);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $apiKey = $user->apiKeys()->updateOrCreate(
            ['provider' => $provider],
            [
                'key' => $validated['key'],
                'is_valid' => $isValid,
                'last_validated_at' => now(),
            ],
        );

        if (! $isValid) {
            throw new InvalidApiKeyException('API key validation failed for '.$provider->label());
        }

        return response()->json([
            'data' => new ApiKeyResource($apiKey),
            'message' => $provider->label().' API key validated successfully.',
        ]);
    }

    /**
     * Remove an API key.
     */
    public function destroy(Request $request, string $provider): JsonResponse
    {
        $providerEnum = ApiKeyProvider::from($provider);
        /** @var \App\Models\User $user */
        $user = $request->user();
        $apiKey = $user->apiKeys()->where('provider', $providerEnum)->first();

        if ($apiKey) {
            $this->authorize('delete', $apiKey);
            $apiKey->delete();
        }

        return response()->json(['success' => true]);
    }

    /**
     * Re-validate an existing key.
     */
    public function revalidate(Request $request, string $provider): JsonResponse
    {
        $providerEnum = ApiKeyProvider::from($provider);
        /** @var \App\Models\User $user */
        $user = $request->user();
        $apiKey = $user->apiKeys()->where('provider', $providerEnum)->first();

        if (! $apiKey) {
            return response()->json(['success' => false, 'message' => 'Key not found.'], 404);
        }

        $this->authorize('update', $apiKey);

        $isValid = $this->validator->validate($providerEnum->value, $apiKey->key);

        if (! $isValid) {
            throw new InvalidApiKeyException('API key validation failed for '.$providerEnum->label());
        }

        $apiKey->update([
            'is_valid' => $isValid,
            'last_validated_at' => now(),
        ]);

        return response()->json([
            'data' => new ApiKeyResource($apiKey),
        ]);
    }

    /**
     * Fetch available models from all connected providers.
     */
    public function models(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $apiKeys = $user->apiKeys()->where('is_valid', true)->get();
        $allModels = [];

        foreach ($apiKeys as $apiKey) {
            $models = $this->validator->fetchModels($apiKey->provider->value, $apiKey->key);
            $allModels = array_merge($allModels, $models);
        }

        return response()->json(['models' => $allModels]);
    }

    /**
     * List user's API keys (masked).
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', ApiKey::class);

        /** @var \App\Models\User $user */
        $user = $request->user();
        $keys = $user->apiKeys;

        return response()->json([
            'data' => ApiKeyResource::collection($keys),
        ]);
    }
}
