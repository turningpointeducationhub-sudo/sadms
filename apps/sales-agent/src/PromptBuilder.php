<?php

declare(strict_types=1);

namespace SalesAgent;

/**
 * Builds the system prompt from prompts/system.md, the company details, the price list and the
 * knowledge files. The text is deterministic (no clock times), so the prompt cache stays warm, and
 * its version hash tells the agent when a conversation's earlier thinking blocks must be dropped.
 */
final class PromptBuilder
{
    public function __construct(
        private readonly Config $config,
        private readonly Pricing $pricing,
        private readonly string $promptsDir,
        private readonly string $knowledgeDir,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $toolDefinitions
     * @return array{text: string, version: string}
     */
    public function build(\DateTimeImmutable $today, array $toolDefinitions): array
    {
        $rules = $this->read($this->promptsDir . '/system.md');

        $files = glob($this->knowledgeDir . '/*.md') ?: [];
        sort($files, SORT_STRING);
        $documents = [];
        foreach ($files as $file) {
            $documents[] = sprintf("<document name=\"%s\">\n%s\n</document>", basename($file), trim($this->read($file)));
        }

        $text = implode("\n\n", [
            "<rules>\n" . trim($rules) . "\n</rules>",
            "<company>\n" . $this->companyBlock() . "\n</company>",
            "<price_list>\n" . $this->pricing->renderForPrompt($today) . "\n</price_list>",
            "<knowledge>\n" . implode("\n\n", $documents) . "\n</knowledge>",
        ]);
        $text = $this->fill($text);

        $version = substr(hash('sha256', $text . "\0" . json_encode($toolDefinitions) . "\0" . $this->config->model), 0, 16);

        return ['text' => $text, 'version' => $version];
    }

    /** @return list<string> placeholders left unfilled (should be empty) */
    public static function unfilledPlaceholders(string $text): array
    {
        preg_match_all('/\{\{[A-Z_]+\}\}/', $text, $m);

        return array_values(array_unique($m[0]));
    }

    private function companyBlock(): string
    {
        $c = $this->config;
        $lines = ['Company: ' . $c->companyName, 'Product: SADMS (Sales & Distribution Management System)'];
        if ($c->websiteUrl !== '') {
            $lines[] = 'Website: ' . $c->websiteUrl;
        }
        if ($c->salesPhone !== '') {
            $lines[] = 'Sales phone: ' . $c->salesPhone;
        }
        if ($c->salesWhatsapp !== '') {
            $lines[] = 'Sales WhatsApp: +' . $c->salesWhatsapp . ' (link: https://wa.me/' . $c->salesWhatsapp . ')';
        }
        if ($c->salesEmail !== '') {
            $lines[] = 'Sales e-mail: ' . $c->salesEmail;
        }
        if ($c->demoUrl !== '') {
            $lines[] = 'Demo booking link: ' . $c->demoUrl;
        }
        $lines[] = 'Service area: ' . $c->serviceArea;
        $lines[] = 'Support hours: ' . $c->supportHours;
        $lines[] = 'Share contact details exactly as written here. If a detail is missing, say the team will contact the visitor instead of inventing one.';

        return implode("\n", $lines);
    }

    private function fill(string $text): string
    {
        $c = $this->config;

        return strtr($text, [
            '{{AGENT_NAME}}' => $c->agentName,
            '{{COMPANY_NAME}}' => $c->companyName,
            '{{SERVICE_AREA}}' => $c->serviceArea,
            '{{SUPPORT_HOURS}}' => $c->supportHours,
            '{{WEBSITE_URL}}' => $c->websiteUrl !== '' ? $c->websiteUrl : 'our website',
        ]);
    }

    private function read(string $path): string
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new \RuntimeException("Cannot read prompt file {$path}");
        }

        return $content;
    }
}
