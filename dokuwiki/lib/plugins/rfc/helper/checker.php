<?php

use dokuwiki\Extension\Plugin;

/**
 * Finds problems with the <rfc> and <rfcindex> tags in raw wiki text
 *
 * @license GPL 2 (http://www.gnu.org/licenses/gpl.html)
 */
class helper_plugin_rfc_checker extends Plugin
{
    /**
     * Whether the text contains an <rfc> or <rfcindex> tag, well-formed or not; only such pages are checked
     */
    public function usesPlugin(string $text): bool
    {
        return (bool)preg_match('/<rfc(?:index)?(?![a-zA-Z0-9_])/', $this->maskLiteralBlocks($text));
    }

    /**
     * Whether the text has a well-formed <rfc> header
     */
    public function hasHeader(string $text): bool
    {
        return (bool)preg_match('~' . helper_plugin_rfc::HEADER_PATTERN . '~', $this->maskLiteralBlocks($text));
    }

    /**
     * Problems with the RFC tags of the text, empty for pages that don't use the plugin
     *
     * @param string|null $previous the saved text; problems it already has are not reported again
     * @return string[] messages prefixed with their line number
     */
    public function check(string $text, ?string $previous = null): array
    {
        if (!$this->usesPlugin($text)) return [];

        $problems = $this->findProblems($text);
        if ($previous !== null) {
            $known = array_column($this->findProblems($previous), 1);
            $problems = array_filter($problems, static fn($problem) => !in_array($problem[1], $known, true));
        }
        return array_values(array_map(fn($problem) => sprintf($this->getLang('error_line'), ...$problem), $problems));
    }

    /**
     * @return array<array{int,string}> [line, message] pairs sorted by line
     */
    protected function findProblems(string $text): array
    {
        /** @var helper_plugin_rfc $rfc */
        $rfc = $this->loadHelper('rfc');
        $text = $this->maskLiteralBlocks($text);
        $problems = [];

        $headers = $this->findTags($text, 'rfc', helper_plugin_rfc::HEADER_PATTERN);
        foreach ($headers as $i => [$line, $tag]) {
            if ($i > 0) $problems[] = [$line, $this->getLang('error_multiple')];
            $errors = $tag === null ? [$this->malformed('rfc')] : $rfc->parseHeader($tag)['errors'];
            foreach ($errors as $error) $problems[] = [$line, $error];
        }

        foreach ($this->findTags($text, 'rfcindex', helper_plugin_rfc::INDEX_PATTERN) as [$line, $tag]) {
            $errors = $tag === null ? [$this->malformed('rfcindex')] : $rfc->parseIndex($tag)['errors'];
            foreach ($errors as $error) $problems[] = [$line, $error];
        }

        usort($problems, static fn($a, $b) => $a[0] <=> $b[0]);
        return $problems;
    }

    /**
     * Locate every <$name tag opener
     *
     * @return array<array{int,?string}> [line, tag] pairs, tag is null when the parser would not recognize it
     */
    protected function findTags(string $text, string $name, string $pattern): array
    {
        preg_match_all('/<' . $name . '(?![a-zA-Z0-9_])/', $text, $matches, PREG_OFFSET_CAPTURE);
        $tags = [];
        foreach ($matches[0] as [, $offset]) {
            $line = substr_count($text, "\n", 0, $offset) + 1;
            $tags[] = [$line, preg_match('~\G' . $pattern . '~', $text, $tag, 0, $offset) ? $tag[0] : null];
        }
        return $tags;
    }

    protected function malformed(string $name): string
    {
        return sprintf($this->getLang('error_malformed'), $name);
    }

    /**
     * Blank out regions the parser shows verbatim, keeping offsets and line numbers intact
     */
    protected function maskLiteralBlocks(string $text): string
    {
        return preg_replace_callback(
            // openers must be whole tags, so an address like <php@example.com> doesn't start a block
            '~<(code|file)(?:\s[^>\n]*)?>.*?</\1>|<(nowiki|html|php)>.*?</\2>|%%.*?%%~si',
            static fn($m) => preg_replace('/[^\n]/', ' ', $m[0]),
            $text
        );
    }
}
