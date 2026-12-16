<?php

namespace App\Http\Middleware;

use App\Models\ActivityLogSystem;
use Closure;
use Illuminate\Http\Request;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogControllerActivity
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $routeAction = $request->route()?->getActionName();

            if (!$routeAction || !str_contains($routeAction, '@')) {
                return $response;
            }

            [$controllerClass, $methodName] = explode('@', $routeAction, 2);
            $methodName = explode('@', $methodName)[0];

            if (!class_exists($controllerClass)) {
                return $response;
            }

            $reflectionClass = new ReflectionClass($controllerClass);
            if (!$reflectionClass->hasMethod($methodName)) {
                return $response;
            }

            $reflectionMethod = new ReflectionMethod($controllerClass, $methodName);
            $docComment = $reflectionMethod->getDocComment() ?: '';

            $meta = $this->parseDocblockAnnotations($docComment);

            if (empty($meta['permission']) && empty($meta['code']) && empty($meta['description'])) {
                return $response;
            }

            $user = $request->user();
            $userName = $this->resolveUserName($user);
            $description = $this->formatDescription($meta['description'] ?? null, $userName);

            $payload = $request->except([
                'password',
                'password_confirmation',
                'current_password',
                'token',
                '_token',
            ]);

            ActivityLogSystem::create([
                'created_by' => $user?->id,
                'updated_by' => $user?->id,
                'permission' => $meta['permission'] ?? ($controllerClass . '::' . $methodName),
                'module_code' => $meta['code'] ?? null,
                'description' => $description,
                'method' => $request->method(),
                'path' => $request->path(),
                'status_code' => $response->getStatusCode(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
                'request_payload' => !empty($payload) ? $payload : null,
                'performed_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function resolveUserName(mixed $user): string
    {
        if (!$user) {
            return 'Système';
        }

        $parts = array_filter([
            $user->login ?? null,
            $user->nom_utilisateur ?? null,
        ]);

        if (!empty($parts)) {
            return trim(implode(' ', $parts));
        }

        return (string) ($user->login ?? $user->email ?? ('Utilisateur #' . $user->id));
    }

    private function formatDescription(?string $description, string $userName): ?string
    {
        if ($description === null || trim($description) === '') {
            return null;
        }

        $text = trim($description);

        if (str_contains($text, ':user_name') || str_contains($text, '{user_name}')) {
            return str_replace([':user_name', '{user_name}'], $userName, $text);
        }

        $lower = mb_strtolower($text);

        if (preg_match('/^(afficher|consulter|voir|lister|ajouter|créer|creer|modifier|mettre à jour|supprimer|exporter|importer|valider|activer|désactiver)\b/u', $lower)) {
            $action = mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
            return "L'utilisateur {$userName} a exécuté l'action : {$action}";
        }

        return "L'utilisateur {$userName} : {$text}";
    }

    /**
     * @return array{permission: ?string, code: ?string, description: ?string}
     */
    private function parseDocblockAnnotations(string $docComment): array
    {
        $result = [
            'permission' => null,
            'code' => null,
            'description' => null,
        ];

        if ($docComment === '') {
            return $result;
        }

        if (preg_match('/@permission\s+([^\r\n*]+)/', $docComment, $matches)) {
            $result['permission'] = trim($matches[1]);
        }

        if (preg_match('/@code\s+([^\r\n*]+)/', $docComment, $matches)) {
            $result['code'] = trim($matches[1]);
        }

        if (preg_match('/@permission_desc\s+([^\r\n*]+)/', $docComment, $matches)) {
            $result['description'] = trim($matches[1]);
        }

        return $result;
    }
}
