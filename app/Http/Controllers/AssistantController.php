<?php

namespace App\Http\Controllers;

use App\Services\AssistantKnowledge;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AssistantController extends Controller
{
    public function chat(Request $request, AssistantKnowledge $knowledge): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'historique' => ['sometimes', 'array', 'max:6'],
            'historique.*.role' => ['required', 'string', 'in:user,assistant'],
            'historique.*.content' => ['required', 'string', 'max:500'],
        ]);

      $agentUrl = (string) config('services.agent.url');

      $agentUrl = preg_replace('/[\x00-\x20\x7F]+/', '', $agentUrl) ?? '';

      $agentUrl = trim($agentUrl);
        $agentUrl = preg_replace('/[\x00-\x20\x7F]+/', '', $agentUrl) ?? '';
        $urlParts = parse_url($agentUrl);
        $scheme = $urlParts['scheme'] ?? null;
        $host = strtolower($urlParts['host'] ?? '');
        $secureOrLocalUrl = $scheme === 'https'
            || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true));
        $validAgentUrl = filter_var($agentUrl, FILTER_VALIDATE_URL)
            && is_array($urlParts)
            && $secureOrLocalUrl
            && $host !== '';

        if (! $validAgentUrl) {
            Log::error('Assistant agent URL is empty or malformed.', [
                'url' => $agentUrl,
            ]);

            return $this->unavailableResponse();
        }

        try {
            $response = Http::timeout(90)
                ->post(rtrim($agentUrl, '/').'/chat', [
                    'message' => $validated['message'],
                    'connaissance' => $knowledge->forQuestion($validated['message']),
                    'historique' => $validated['historique'] ?? [],
                ]);
        } catch (ConnectionException $exception) {
            Log::error('Unable to connect to the assistant agent.', [
                'exception' => $exception->getMessage(),
                'url' => $agentUrl,
            ]);

            return $this->unavailableResponse();
        }

        $answer = $response->json('reponse');
        if (! $response->successful()) {
            Log::error('Assistant agent returned an error.', [
                'status' => $response->status(),
                'body' => mb_substr($response->body(), 0, 2000),
            ]);

            return $this->unavailableResponse();
        }

        $answer = $response->json('reponse');

        if (! is_string($answer) || trim($answer) === '') {
            Log::error('Assistant agent returned an empty answer.', [
                'body' => mb_substr($response->body(), 0, 2000),
            ]);

            return $this->unavailableResponse();
        
        }

        return response()->json(['reponse' => trim($answer)]);
    }

    private function unavailableResponse(): JsonResponse
    {
        return response()->json([
            'message' => "L'assistant est momentanément indisponible, réessayez plus tard.",
        ], 503);
    }
}
