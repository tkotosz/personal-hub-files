<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Contract endpoint: the service's MCP tool files (`mcp-tools/<variant>.graphql`), which the
 * platform's bin/compose-schema collects for its MCP servers (personal-hub's
 * contract/mcp-tools.md). The label `personal-hub.mcp-tools` names the variants served.
 */
#[AsController]
final class McpToolsController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    #[Route('/mcp-tools/{variant}.graphql', requirements: ['variant' => 'admin|public'], methods: ['GET'])]
    public function tools(string $variant): Response
    {
        $path = $this->projectDir . '/mcp-tools/' . $variant . '.graphql';
        if (!is_file($path)) {
            throw new NotFoundHttpException('No ' . $variant . ' MCP tools.');
        }

        return new Response((string) file_get_contents($path), 200, ['content-type' => 'application/graphql; charset=utf-8']);
    }
}
