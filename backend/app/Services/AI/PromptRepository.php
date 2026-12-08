<?php

namespace App\Services\AI;

use RuntimeException;

/**
 * Prompts are versioned files: resources/prompts/{version}/{name}.md.
 * The version is saved on each analysis. To change a prompt, add a new version folder.
 */
class PromptRepository
{
    public function version(): string
    {
        return (string) config('bayanuk.ai.prompt_version');
    }

    /**
     * @param  array<string, string>  $values  Replaces {{name}} in the prompt
     */
    public function get(string $name, array $values = []): string
    {
        $path = resource_path("prompts/{$this->version()}/{$name}.md");
        $prompt = is_file($path) ? file_get_contents($path) : false;

        if ($prompt === false) {
            throw new RuntimeException("Prompt not found: {$path}");
        }

        foreach ($values as $key => $value) {
            $prompt = str_replace('{{'.$key.'}}', $value, $prompt);
        }

        return $prompt;
    }
}
