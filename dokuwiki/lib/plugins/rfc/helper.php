<?php

use dokuwiki\Cache\Cache;
use dokuwiki\Extension\Plugin;

/**
 * Shared logic for RFC metadata: parsing tags and collecting all RFCs of the namespace
 *
 * @license GPL 2 (http://www.gnu.org/licenses/gpl.html)
 */
class helper_plugin_rfc extends Plugin
{
    /** Attribute values are double or single quoted, so either quote can appear inside the other */
    public const HEADER_PATTERN = '<rfc(?:\s+[a-zA-Z_]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*\s*/>';
    public const INDEX_PATTERN = '<rfcindex(?:\s+[a-zA-Z_]+\s*=\s*(?:"[^"]*"|\'[^\']*\'))*\s*/>';

    /** Canonical statuses, in the order the index lists them */
    public const STATUSES = [
        'Draft',
        'Under Discussion',
        'Voting',
        'Accepted',
        'Implemented',
        'Declined',
        'Withdrawn',
        'Inactive',
        'Obsolete',
    ];

    protected const ALIASES = [
        'in draft' => 'Draft',
        'discussion' => 'Under Discussion',
        'in discussion' => 'Under Discussion',
        'vote' => 'Voting',
        'in voting' => 'Voting',
        'voting started' => 'Voting',
        'approved' => 'Accepted',
        'rejected' => 'Declined',
        'abandoned' => 'Inactive',
        'superseded' => 'Obsolete',
    ];

    /** Fields accepted on the <rfc .../> tag besides status */
    public const FIELDS = ['title', 'version', 'created', 'authors', 'target', 'discussion', 'voting', 'implementation'];

    public const INDEX_ATTRIBUTES = ['status', 'level', 'feeds'];

    /** Bump to invalidate cached entry lists when their shape changes */
    protected const CACHE_VERSION = 4;

    /**
     * Map a user supplied status to its canonical spelling
     *
     * @return string|null null for unknown statuses
     */
    public function normalizeStatus(string $status): ?string
    {
        $key = strtolower(trim(preg_replace('/[\s_-]+/', ' ', $status)));
        foreach (self::STATUSES as $canonical) {
            if (strtolower($canonical) === $key) return $canonical;
        }
        return self::ALIASES[$key] ?? null;
    }

    /**
     * Parse a comma separated list of statuses, silently dropping unknown ones
     *
     * @return string[] canonical statuses, empty when nothing valid was given
     */
    public function parseStatusList(string $list): array
    {
        $statuses = array_filter(array_map([$this, 'normalizeStatus'], explode(',', $list)));
        return array_values(array_unique($statuses));
    }

    /**
     * Parse key="value" and key='value' attributes of a tag
     *
     * @return array<string,string> lowercased keys
     */
    public function parseAttributes(string $tag): array
    {
        preg_match_all('/([a-zA-Z_]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/', $tag, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $attributes = [];
        foreach ($matches as $m) {
            $attributes[strtolower($m[1])] = trim($m[2] ?? $m[3] ?? '');
        }
        return $attributes;
    }

    /**
     * Parse and validate an <rfc .../> tag
     *
     * @return array normalized fields plus 'status' (null when invalid) and 'errors'
     */
    public function parseHeader(string $tag): array
    {
        $attributes = $this->parseAttributes($tag);
        $errors = $this->unknownAttributeErrors($attributes, array_merge(['status'], self::FIELDS));

        $rawStatus = $attributes['status'] ?? '';
        $status = $this->normalizeStatus($rawStatus);
        if ($status === null) {
            $errors[] = ($rawStatus === ''
                    ? $this->getLang('status_missing')
                    : sprintf($this->getLang('status_unknown'), $rawStatus))
                . ' ' . sprintf($this->getLang('status_valid'), implode(', ', self::STATUSES));
        }

        $data = ['status' => $status];
        foreach (self::FIELDS as $field) {
            $data[$field] = $attributes[$field] ?? '';
        }
        $data['target'] = $this->parseTargets($data['target'], $errors);
        $data['authors'] = $this->parseAuthors($data['authors']);

        if ($data['created'] !== '' && !$this->isIsoDate($data['created'])) {
            $errors[] = sprintf($this->getLang('error_created'), $data['created']);
        }
        foreach (['discussion', 'voting'] as $field) {
            if ($data[$field] !== '' && !$this->isUrl($data[$field])) {
                $errors[] = sprintf($this->getLang('error_url'), $field, $data[$field]);
            }
        }

        $data['errors'] = $errors;
        return $data;
    }

    /**
     * Parse and validate an <rfcindex .../> tag
     *
     * @return array{statuses:string[],level:int,feeds:bool,errors:string[]}
     */
    public function parseIndex(string $tag): array
    {
        $attributes = $this->parseAttributes($tag);
        $errors = $this->unknownAttributeErrors($attributes, self::INDEX_ATTRIBUTES);

        $statuses = [];
        foreach (explode(',', $attributes['status'] ?? '') as $raw) {
            if (trim($raw) === '') continue;
            $status = $this->normalizeStatus($raw);
            if ($status === null) {
                $errors[] = sprintf($this->getLang('status_unknown'), trim($raw))
                    . ' ' . sprintf($this->getLang('status_valid'), implode(', ', self::STATUSES));
            } else {
                $statuses[] = $status;
            }
        }

        $level = $attributes['level'] ?? '2';
        if (!preg_match('/^[1-5]$/', $level)) {
            $errors[] = sprintf($this->getLang('error_level'), $level);
            $level = '2';
        }

        $feeds = $attributes['feeds'] ?? 'yes';
        if (!in_array($feeds, ['yes', 'no'], true)) {
            $errors[] = sprintf($this->getLang('error_feeds'), $feeds);
        }

        return [
            'statuses' => array_values(array_unique($statuses)),
            'level' => (int)$level,
            'feeds' => $feeds !== 'no',
            'errors' => $errors,
        ];
    }

    /**
     * Whether edits to this page are checked: pages of the RFC namespace and its start page holding the index
     */
    public function isRfcPage(string $id): bool
    {
        $ns = cleanID($this->getConf('namespace'));
        return $id === $ns || str_starts_with($id, $ns . ':');
    }

    /**
     * File touched whenever an RFC page is saved; caches of the RFC list and index pages depend on it
     */
    public function changeMarker(): string
    {
        global $conf;
        return $conf['cachedir'] . '/plugin_rfc.changed';
    }

    /**
     * Whether a page is excluded from the index, like the RFC template
     */
    public function isSkipped(string $id): bool
    {
        $skip = array_filter(array_map('cleanID', explode(',', (string)$this->getConf('skip'))));
        return in_array($id, $skip, true);
    }

    /**
     * @return string[] sorted ids of all pages in the RFC namespace, regardless of ACLs
     */
    public function namespacePages(): array
    {
        global $conf;

        $ns = cleanID($this->getConf('namespace'));
        $pages = [];
        search($pages, $conf['datadir'], 'search_allpages', ['skipacl' => true], utf8_encodeFN(str_replace(':', '/', $ns)));
        $ids = array_column($pages, 'id');
        sort($ids);
        return $ids;
    }

    /**
     * Split an authors attribute into individual authors, separated by semicolons if any, else by commas
     *
     * @return array<array{name:string,email:string}>
     */
    public function parseAuthors(string $authors): array
    {
        $result = [];
        foreach (explode(str_contains($authors, ';') ? ';' : ',', $authors) as $author) {
            $author = trim($author);
            if ($author === '') continue;
            if (preg_match('/^(.*?)\s*<([^>]+@[^>]+)>$/', $author, $m)) {
                $result[] = ['name' => $m[1] !== '' ? $m[1] : $m[2], 'email' => $m[2]];
            } else {
                $result[] = ['name' => $author, 'email' => ''];
            }
        }
        return $result;
    }

    /**
     * Parse "8.4 (deprecation), PHP 9.0 (removal)" into versions sorted from oldest to newest
     *
     * @param string[] $errors receives a message per unparsable item
     * @return array<array{version:string,note:string}>
     */
    public function parseTargets(string $value, array &$errors = []): array
    {
        $targets = [];
        // commas inside a note, as in "8.4 (deprecation, warnings)", don't separate versions
        foreach (preg_split('/,(?![^()]*\))/', $value) as $item) {
            $item = trim($item);
            if ($item === '') continue;
            if (!preg_match('/^(?:PHP\s*)?(\d+\.\d+(?:\.\d+)?)\s*(?:\(([^()]*)\))?$/i', $item, $m)) {
                $errors[] = sprintf($this->getLang('error_target'), $item);
                continue;
            }
            $targets[] = ['version' => $m[1], 'note' => trim($m[2] ?? '')];
        }
        usort($targets, static fn($a, $b) => version_compare($a['version'], $b['version']));
        return $targets;
    }

    /**
     * Plain text rendering of a target list, e.g. "PHP 8.4 (deprecation), PHP 9.0 (removal)"
     */
    public function formatTargets(array $targets): string
    {
        return implode(', ', array_map(
            static fn($target) => 'PHP ' . $target['version'] . ($target['note'] !== '' ? ' (' . $target['note'] . ')' : ''),
            $targets
        ));
    }

    /**
     * HTML block listing validation errors
     */
    public function renderErrors(array $errors): string
    {
        $html = '<div class="plugin_rfc_error"><ul>';
        foreach ($errors as $error) {
            $html .= '<li>' . hsc($error) . '</li>';
        }
        return $html . '</ul></div>';
    }

    /**
     * Strip the conventional "PHP RFC:" prefix from a page title
     */
    public function shortTitle(string $title): string
    {
        return preg_replace('/^\s*(PHP\s+)?RFC\s*:\s*/i', '', $title);
    }

    /**
     * All publicly readable RFCs with structured metadata, sorted by status, target and title
     *
     * @param string[] $statuses only return these statuses, all when empty
     * @return array[]
     */
    public function getEntries(array $statuses = []): array
    {
        $entries = $this->loadEntries();
        if ($statuses) {
            $entries = array_values(array_filter(
                $entries,
                static fn($entry) => in_array($entry['status'], $statuses, true)
            ));
        }
        return $entries;
    }

    /**
     * Group entries by status in canonical order, omitting empty groups
     *
     * @return array<string,array[]>
     */
    public function groupByStatus(array $entries): array
    {
        $groups = array_fill_keys(self::STATUSES, []);
        foreach ($entries as $entry) {
            $groups[$entry['status']][] = $entry;
        }
        return array_filter($groups);
    }

    protected function unknownAttributeErrors(array $attributes, array $known): array
    {
        $errors = [];
        foreach (array_diff(array_keys($attributes), $known) as $unknown) {
            $errors[] = sprintf($this->getLang('error_attribute'), $unknown, implode(', ', $known));
        }
        return $errors;
    }

    protected function isIsoDate(string $date): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    public function isUrl(string $value): bool
    {
        return (bool)preg_match('#^https?://\S+$#i', $value);
    }

    protected function loadEntries(): array
    {
        $ns = cleanID($this->getConf('namespace'));
        // the cache is shared by all users, so it only ever holds what anonymous visitors may read
        $cache = new Cache('plugin_rfc_entries:' . self::CACHE_VERSION . ':' . $ns, '.rfc');
        $depends = [
            'files' => array_merge(
                [$this->changeMarker()],
                glob(__DIR__ . '/*.php'),
                getConfigFiles('main')
            ),
            'age' => 3600,
        ];
        if ($cache->useCache($depends)) {
            $entries = unserialize($cache->retrieveCache(false), ['allowed_classes' => false]);
            if (is_array($entries)) return $entries;
        }

        $entries = $this->collectEntries();
        $cache->storeCache(serialize($entries));
        return $entries;
    }

    protected function collectEntries(): array
    {
        $entries = [];
        foreach ($this->namespacePages() as $id) {
            if ($this->isSkipped($id) || auth_aclcheck($id, '', []) < AUTH_READ) continue;
            $mtime = (int)@filemtime(wikiFN($id));

            // re-renders only pages saved since their metadata was built, without DokuWiki's 5 pages per request limit
            $meta = p_get_metadata($id, '', METADATA_RENDER_USING_SIMPLE_CACHE | METADATA_RENDER_UNLIMITED);
            $rfc = $meta['plugin_rfc'] ?? null;
            if (!is_array($rfc) || empty($rfc['status'])) continue;

            $title = $rfc['title'] !== '' ? $rfc['title'] : ($meta['title'] ?? '');
            $entries[] = [
                'id' => $id,
                'title' => $this->shortTitle($title !== '' ? $title : noNS($id)),
                'status' => $rfc['status'],
                'status_since' => (int)($meta['plugin_rfc_status']['since'] ?? $mtime),
                'version' => $rfc['version'],
                'created' => $rfc['created'],
                // metadata written by older plugin versions may hold these as strings
                'authors' => is_array($rfc['authors'] ?? null) ? $rfc['authors'] : [],
                'target' => is_array($rfc['target'] ?? null) ? $rfc['target'] : [],
                'discussion' => $rfc['discussion'],
                'voting' => $rfc['voting'] ?? '',
                'implementation' => $rfc['implementation'],
                'modified' => $mtime,
            ];
        }

        $order = array_flip(self::STATUSES);
        usort($entries, static function ($a, $b) use ($order) {
            return $order[$a['status']] <=> $order[$b['status']]
                ?: version_compare($b['target'][0]['version'] ?? '', $a['target'][0]['version'] ?? '')
                ?: $b['status_since'] <=> $a['status_since']
                ?: strnatcasecmp($a['title'], $b['title']);
        });

        return $entries;
    }
}
