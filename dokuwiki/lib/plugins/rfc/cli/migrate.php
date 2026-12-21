<?php

use dokuwiki\Extension\CLIPlugin;
use splitbrain\phpcli\Options;

/**
 * Convert free-text RFC headers into <rfc/> tags: php bin/plugin.php rfc_migrate [--write --user NAME] [page ...]
 *
 * @license GPL 2 (http://www.gnu.org/licenses/gpl.html)
 */
class cli_plugin_rfc_migrate extends CLIPlugin
{
    protected const SUMMARY = 'Convert RFC header to <rfc> tag';

    protected const KEYS = [
        '/^status$/' => 'status',
        '/^version$/' => 'version',
        '/^(date|created?( date| on)?|date created)$/' => 'created',
        '/^authors?(\(s\))?$/' => 'authors',
        '/^(targets?|target (php )?versions?|proposed (for|(php )?versions?))$/' => 'target',
        '/^discussion( thread)?$/' => 'discussion',
        '/^vot(e|ing)( thread)?$/' => 'voting',
        '/^implementation$/' => 'implementation',
    ];

    protected const PLACEHOLDER = '/^(|tbd|tba|n\/?a|none|-+|\?+|todo)$|\.\.\.|…/i';

    /** @var helper_plugin_rfc */
    protected $helper;

    /** @var helper_plugin_rfc_checker */
    protected $checker;

    /** @inheritdoc */
    protected function setup(Options $options)
    {
        $options->setHelp(
            'Convert the free-text header list of RFC pages ("  * Status: ...") into an <rfc/> tag. ' .
            'The status is taken from the section the RFC is listed in on the hand-maintained index page, ' .
            'falling back to the page\'s own Status line. Lines that can\'t be converted are kept below the tag. ' .
            'Without --write nothing is saved.'
        );
        $options->registerArgument('pages', 'Page ids to convert, default all pages of the RFC namespace', false);
        $options->registerOption('write', 'Save the converted pages', 'w');
        $options->registerOption('user', 'User the edits are attributed to, required with --write', 'u', 'username');
        $options->registerOption('show', 'Print the old and new header of each converted page', 's');
        $options->registerOption('index', 'Hand-maintained index page, default the RFC namespace page', 'i', 'page');
    }

    /** @inheritdoc */
    protected function main(Options $options)
    {
        global $INPUT;

        $this->helper = $this->loadHelper('rfc');
        $this->checker = $this->loadHelper('rfc_checker');
        $write = (bool)$options->getOpt('write');
        $user = (string)$options->getOpt('user');
        if ($write && $user === '') {
            $this->fatal('--write needs --user, so the edits are attributed and marked minor instead of mailing subscribers');
        }
        // saves by a logged-in user can be minor edits, which skip notification mails
        if ($user !== '') $INPUT->server->set('REMOTE_USER', $user);

        $indexId = cleanID($options->getOpt('index') ?: $this->getConf('namespace'));
        $listed = $this->parseIndexPage($indexId);
        $this->info(count($listed) . " RFC(s) listed on $indexId");

        $counts = ['converted' => 0, 'already' => 0, 'skipped' => 0];
        foreach ($options->getArgs() ?: $this->helper->namespacePages() as $id) {
            $id = cleanID($id);
            if ($id === $indexId || $this->helper->isSkipped($id)) continue;
            if (!page_exists($id)) {
                $this->error("$id: page does not exist");
                $counts['skipped']++;
                continue;
            }

            $text = rawWiki($id);
            if ($this->checker->hasHeader($text)) {
                $counts['already']++;
                continue;
            }

            $result = $this->convert($id, $text, $listed[$id] ?? null);
            if (is_string($result)) {
                $this->warning("$id: skipped, $result");
                $counts['skipped']++;
                continue;
            }

            $errors = $this->checker->check($result['text'], $text);
            if ($errors) {
                $this->error("$id: skipped, the converted header is invalid: " . implode(' ', $errors));
                $counts['skipped']++;
                continue;
            }

            $this->info("$id: " . implode('; ', $result['notes']));
            if ($options->getOpt('show')) {
                echo $result['old'], "\n  =>\n", $result['new'], "\n\n";
            }
            $counts['converted']++;
            if (!$write) continue;

            $lockedBy = checklock($id);
            if ($lockedBy !== false) {
                $this->warning("$id: not saved, locked by $lockedBy");
                $counts['converted']--;
                $counts['skipped']++;
                continue;
            }
            // without this every RFC would show the migration as its last status change
            p_set_metadata($id, ['plugin_rfc_status' => [
                'status' => $result['status'],
                'since' => filemtime(wikiFN($id)),
            ]], false, true);
            saveWikiText($id, $result['text'], self::SUMMARY, true);
        }

        $verb = $write ? 'converted' : 'would be converted';
        $this->success(sprintf(
            '%d page(s) %s, %d already have a header, %d skipped',
            $counts['converted'],
            $verb,
            $counts['already'],
            $counts['skipped']
        ));
    }

    /**
     * Map page ids to the status section, and for implemented RFCs the PHP version subsection, they're listed under
     *
     * @return array<string,array{status:string,version:?string}>
     */
    protected function parseIndexPage(string $id): array
    {
        $listed = [];
        $status = null;
        $version = null;
        foreach (explode("\n", page_exists($id) ? rawWiki($id) : '') as $line) {
            if (preg_match('/^\s*={5}\s*(.+?)\s*={5}\s*$/', $line, $m)) {
                $status = $this->helper->normalizeStatus($m[1])
                    ?? $this->helper->normalizeStatus(preg_replace('/\s+phase$/i', '', $m[1]));
                $version = null;
            } elseif (preg_match('/^\s*={4}\s*(.+?)\s*={4}\s*$/', $line, $m)) {
                $version = preg_match('/^PHP\s*(\d+\.\d+)$/i', $m[1], $v) ? $v[1] : null;
            } elseif ($status && preg_match('/^\s+[*-].*?\[\[\s*(rfc[:\/][^|\]#]+)/i', $line, $m)) {
                $listed[cleanID(str_replace('/', ':', $m[1]))] ??= [
                    'status' => $status,
                    'version' => $status === 'Implemented' ? $version : null,
                ];
            }
        }
        return $listed;
    }

    /**
     * @param array|null $listed index entry of the page
     * @return array|string the conversion, or why the page was skipped
     */
    protected function convert(string $id, string $text, ?array $listed)
    {
        $lines = explode("\n", $text);

        // the header list follows the first heading, possibly after blank lines
        $start = 0;
        foreach ($lines as $i => $line) {
            if (trim($line) === '') continue;
            if (preg_match('/^\s*={2,}.*={2,}\s*$/', $line)) $start = $i + 1;
            break;
        }
        while (isset($lines[$start]) && trim($lines[$start]) === '') $start++;

        $items = [];
        $end = $start;
        while (isset($lines[$end]) && preg_match('/^( {2,}|\t)\s*[*-]/', $lines[$end])) {
            if (preg_match('/^ {2}[*-]\s*([^:]+?)\s*:\s*(.*?)\s*$/', $lines[$end], $m)) {
                $items[] = [
                    'key' => strtolower(trim(str_replace(['**', '//'], '', $m[1]))),
                    'value' => trim(preg_replace('~^(\*\*|//)~', '', $m[2])),
                    'lines' => [$lines[$end]],
                    'children' => [],
                ];
            } elseif ($items && preg_match('/^ {3,}[*-]\s*(.*?)\s*$/', $lines[$end], $m)) {
                $items[array_key_last($items)]['lines'][] = $lines[$end];
                $items[array_key_last($items)]['children'][] = $m[1];
            } else {
                break;
            }
            $end++;
        }

        $fields = [];
        $kept = [];
        $notes = [];
        $pageStatus = null;
        foreach ($items as $item) {
            if ($this->isSelfLink($id, $item)) continue;
            $field = $this->fieldFor($item['key']);
            if ($field === 'status') {
                $pageStatus = $item['value'];
                continue;
            }
            $value = $field ? $this->convertValue($field, $item['value'], $item['children']) : null;
            if ($field && $value === '') continue;
            if ($field === 'authors' && $value !== null && isset($fields['authors'])) {
                $fields['authors'] .= ', ' . $value;
                continue;
            }
            if ($value === null || isset($fields[$field])) {
                array_push($kept, ...$item['lines']);
                continue;
            }
            $fields[$field] = $value;
        }

        if ($listed) {
            $status = $listed['status'];
            if ($pageStatus !== null && $this->statusFromText($pageStatus) !== $status) {
                $notes[] = "page says \"$pageStatus\"";
            }
        } else {
            if ($pageStatus === null) return 'not listed on the index page and no Status line found';
            $status = $this->statusFromText($pageStatus);
            if ($status === null) return "not listed on the index page and unknown status \"$pageStatus\"";
            $notes[] = 'status from page';
        }

        if ($status === 'Implemented') {
            $version = $listed['version'] ?? (preg_match('/\b(\d+\.\d+(?:\.\d+)?)\b/', (string)$pageStatus, $m) ? $m[1] : null);
            if ($version !== null) {
                $versions = array_column($this->helper->parseTargets($fields['target'] ?? ''), 'version');
                if (!in_array($version, $versions, true)) {
                    if (isset($fields['target'])) $notes[] = "target \"{$fields['target']}\" replaced by $version";
                    $fields['target'] = $version;
                }
            }
        }

        $attributes = ['status' => $status];
        foreach (helper_plugin_rfc::FIELDS as $field) {
            if (isset($fields[$field])) $attributes[$field] = $fields[$field];
        }

        $tag = '<rfc';
        foreach ($attributes as $name => $value) {
            $quote = str_contains($value, '"') ? "'" : '"';
            if ($quote === "'" && str_contains($value, "'")) return "the $name value has both kinds of quotes";
            $tag .= ($tag === '<rfc' ? ' ' : "\n     ") . $name . '=' . $quote . $value . $quote;
        }
        $tag .= count($attributes) > 1 ? "\n/>" : ' />';

        $new = implode("\n", array_merge([$tag], $kept));
        $replacement = [$new];
        if (isset($lines[$end]) && trim($lines[$end]) !== '') $replacement[] = '';
        array_splice($lines, $start, $end - $start, $replacement);

        array_unshift($notes, $status . (isset($fields['target']) ? ' ' . $fields['target'] : ''));
        if ($kept) $notes[] = count($kept) . ' line(s) kept';

        return [
            'text' => implode("\n", $lines),
            'status' => $status,
            'notes' => $notes,
            'old' => implode("\n", array_slice(explode("\n", $text), $start, $end - $start)),
            'new' => $new,
        ];
    }

    /**
     * "First Published at" lines that point to the page itself carry no information
     */
    protected function isSelfLink(string $id, array $item): bool
    {
        if (!preg_match('/^first published( at)?$/', $item['key']) || $item['children']) return false;
        $url = strtolower(rtrim(str_replace(':', '/', $this->unwrapLink($item['value'])), '/'));
        return str_ends_with($url, '/' . str_replace(':', '/', $id));
    }

    protected function fieldFor(string $key): ?string
    {
        foreach (self::KEYS as $pattern => $field) {
            if (preg_match($pattern, trim($key))) return $field;
        }
        return null;
    }

    /**
     * @param string[] $children nested list items below the line
     * @return string|null the attribute value, '' for a placeholder to drop, null to keep the line as it is
     */
    protected function convertValue(string $field, string $value, array $children): ?string
    {
        if ($field === 'authors') return $this->convertAuthors(array_merge([$value], $children));
        if ($children) return null;
        if (preg_match(self::PLACEHOLDER, $value)) return '';

        switch ($field) {
            case 'version':
                return preg_match('/^[\w.-]{1,20}$/', $value) ? $value : null;
            case 'created':
                if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m)) {
                    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? sprintf('%s-%02d-%02d', $m[1], $m[2], $m[3]) : null;
                }
                // only spelled-out months, so "03/04/2013" isn't guessed as either day order
                $time = preg_match('/^[\w ,.]+$/', $value) && preg_match('/[a-z]{3}/i', $value) ? strtotime($value) : false;
                return $time ? date('Y-m-d', $time) : null;
            case 'target':
                $value = preg_replace('/\s*(?:&|\band\b|;|\/)\s*/i', ', ', $value);
                $errors = [];
                $targets = $this->helper->parseTargets($value, $errors);
                if ($errors || !$targets) return null;
                return implode(', ', array_map(
                    static fn($t) => $t['version'] . ($t['note'] !== '' ? ' (' . $t['note'] . ')' : ''),
                    $targets
                ));
            default:
                $url = $this->unwrapLink($value);
                if ($this->helper->isUrl($url)) return $url;
                // implementation may be plain text, the others must be links
                $isPlainText = !preg_match('/\[\[|\{\{|<|https?:/', $value) && strlen($value) <= 200;
                return $field === 'implementation' && $isPlainText ? $value : null;
        }
    }

    protected function unwrapLink(string $value): string
    {
        return preg_match('/^\[\[\s*([^|\]]+?)\s*(?:\|[^\]]*)?\]\]$/', $value, $m) ? $m[1] : $value;
    }

    /**
     * Normalize "Name, email", "Name <email>", "Name (email)" and lists of them into "Name <email>, ..."
     *
     * @param string[] $chunks the line value and its nested list items
     */
    protected function convertAuthors(array $chunks): ?string
    {
        $separators = '/\s*(?:,|;|&|\/|\band\b)\s*/iu';
        $authors = [];
        foreach ($chunks as $chunk) {
            $chunk = preg_replace('/\[\[\s*(?:mailto:)?([^|\]]+@[^|\]]+?)\s*\|\s*([^\]]+?)\s*\]\]/i', '$2 <$1>', $chunk);
            $chunk = preg_replace('/\[\[\s*(?:mailto:)?([^|\]]+@[^|\]]+?)\s*\]\]/i', '$1', $chunk);
            if (str_contains($chunk, '[[')) return null;
            if (preg_match(self::PLACEHOLDER, trim($chunk))) continue;

            preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $chunk, $emails, PREG_OFFSET_CAPTURE);
            $offset = 0;
            foreach ($emails[0] as [$email, $position]) {
                $names = preg_split($separators, $this->trimAuthor(substr($chunk, $offset, $position - $offset)));
                $name = array_pop($names);
                foreach ($names as $other) $authors[] = $this->trimAuthor($other);
                $authors[] = trim($this->trimAuthor($name) . " <$email>");
                $offset = $position + strlen($email);
            }
            foreach (preg_split($separators, $this->trimAuthor(substr($chunk, $offset))) as $name) {
                $authors[] = $this->trimAuthor($name);
            }
        }
        $authors = array_filter($authors, static fn($a) => $a !== '');
        foreach ($authors as $author) {
            // leftovers like "x.at.example.com>" or "x at example dot com" are obfuscated addresses, kept as written
            $name = preg_replace('/\s*<[^<>\s]+@[^<>\s]+>$/', '', $author);
            if (preg_match('/[<>\[\]@#]|\bdot\b/i', $name)) return null;
        }
        return $authors ? implode(', ', $authors) : null;
    }

    protected function trimAuthor(string $text): string
    {
        return preg_replace('/^[\s,;:<>()&\[\]\/]+|[\s,;:<>()&\[\]\/]+$/u', '', $text);
    }

    /**
     * Status of a free-text status line like "Implemented in PHP 8.1 (see notes)"
     */
    protected function statusFromText(string $text): ?string
    {
        $status = $this->helper->normalizeStatus($text);
        if ($status !== null) return $status;
        foreach (helper_plugin_rfc::STATUSES as $candidate) {
            if (stripos(ltrim($text), $candidate) === 0) return $candidate;
        }
        return null;
    }
}
