<?php

declare(strict_types=1);

namespace App\Http;

use App\Access\CallerTokens;
use App\GraphQL\FileSchema;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The admin GraphQL endpoint (a federation subgraph). The caller comes from the identity token:
 * the gateways send the owner's; a service calling directly sends its own.
 */
#[AsController]
final class GraphQLController
{
    public function __construct(
        private readonly FileSchema $schema,
        private readonly CallerTokens $tokens,
    ) {
    }

    #[Route('/graphql/admin', methods: ['POST'])]
    public function admin(Request $request): JsonResponse
    {
        $body = json_decode($request->getContent(), true);
        if (!is_array($body) || !is_string($body['query'] ?? null)) {
            return new JsonResponse(['errors' => [['message' => 'Expected a JSON body with a "query" string.']]], 400);
        }

        return new JsonResponse($this->schema->admin($this->tokens->callerOf($request->headers->get('Authorization')))->execute(
            $body['query'],
            is_array($body['variables'] ?? null) ? $body['variables'] : null,
            is_string($body['operationName'] ?? null) ? $body['operationName'] : null,
        ));
    }
}
