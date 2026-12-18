<?php

namespace App\Mcp\Tools;

use App\LiveEditor\LiveEditorException;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/** A tool described by a name, a schema and a function. See ToolCatalog. */
class LiveTool extends Tool
{
    public function __construct(
        private string $toolName,
        private string $toolDescription,
        private bool $readOnly,
        private Closure $toolSchema,
        private Closure $handler,
    ) {}

    public function name(): string
    {
        return $this->toolName;
    }

    public function title(): string
    {
        return ucfirst(str_replace('_', ' ', $this->toolName));
    }

    public function description(): string
    {
        return $this->toolDescription;
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => $this->readOnly, 'destructiveHint' => ! $this->readOnly, 'openWorldHint' => false];
    }

    public function schema(JsonSchema $schema): array
    {
        return ($this->toolSchema)($schema);
    }

    public function handle(Request $request): Response
    {
        try {
            return Response::json(($this->handler)($request));
        } catch (LiveEditorException $e) {
            return Response::error($e->getMessage());
        }
    }
}
