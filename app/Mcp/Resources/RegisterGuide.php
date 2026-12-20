<?php

namespace App\Mcp\Resources;

use App\Support\Agents\RecordCatalogue;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('registers')]
#[Uri('gestlab://registers')]
#[Title('Registos e filtros')]
#[Description('Os registos que se podem procurar, o que cada um guarda e os filtros que aceita.')]
#[MimeType('text/markdown')]
class RegisterGuide extends Resource
{
    public function handle(): Response
    {
        $lines = ['# Registos do GestLab', ''];
        foreach (RecordCatalogue::describe() as $register) {
            $lines[] = "## {$register['label']} (`{$register['type']}`)";
            $lines[] = $register['about'];
            foreach ($register['filters'] ?? [] as $name => $about) {
                $lines[] = "- `{$name}`: {$about}";
            }
            $lines[] = implode(' ', array_filter([
                isset($register['period']) ? 'Aceita from e to.' : null,
                isset($register['record']) ? 'Lê-se com read-record.' : null,
                isset($register['document']) ? 'Tem PDF em document-link.' : null,
            ]));
            $lines[] = '';
        }

        return Response::text(implode("\n", $lines));
    }
}
