<?php

use dokuwiki\Cache\CacheRenderer;
use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\Event;
use dokuwiki\Extension\EventHandler;

/**
 * Keeps generated RFC indexes fresh and serves the RFC list as JSON and RSS
 *
 * @license GPL 2 (http://www.gnu.org/licenses/gpl.html)
 */
class action_plugin_rfc extends ActionPlugin
{
    /** @inheritdoc */
    public function register(EventHandler $controller)
    {
        $controller->register_hook('PARSER_CACHE_USE', 'BEFORE', $this, 'handleCacheUse');
        $controller->register_hook('COMMON_WIKIPAGE_SAVE', 'AFTER', $this, 'handlePageSaved');
        $controller->register_hook('ACTION_ACT_PREPROCESS', 'BEFORE', $this, 'handleSave');
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handleAjax');
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handleValidate');
        $controller->register_hook('FEED_OPTS_POSTPROCESS', 'AFTER', $this, 'handleFeedOptions');
        $controller->register_hook('FEED_MODE_UNKNOWN', 'BEFORE', $this, 'handleFeedMode');
        $controller->register_hook('FEED_ITEM_ADD', 'BEFORE', $this, 'handleFeedItem');
    }

    /**
     * Invalidate pages containing <rfcindex/> whenever an RFC page changes
     */
    public function handleCacheUse(Event $event)
    {
        /** @var CacheRenderer $cache */
        $cache = $event->data;
        if ($cache->mode !== 'xhtml' || empty($cache->page)) return;
        if (!p_get_metadata($cache->page, 'plugin_rfc_index', METADATA_DONT_RENDER)) return;

        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        $cache->depends['files'][] = $helper->changeMarker();
    }

    /**
     * Mark the RFC list as changed
     */
    public function handlePageSaved(Event $event)
    {
        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        if ($helper->isRfcPage($event->data['id'])) {
            io_saveFile($helper->changeMarker(), (string)time());
        }
    }

    /**
     * Turn a save with new RFC tag errors into a preview, which keeps the text and shows the errors
     */
    public function handleSave(Event $event)
    {
        global $ID, $PRE, $TEXT, $SUF;

        if ($event->data !== 'save') return;

        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        if (!$helper->isRfcPage($ID)) return;

        /** @var helper_plugin_rfc_checker $checker */
        $checker = $this->loadHelper('rfc_checker');
        $errors = $checker->check(con($PRE, $TEXT, $SUF, true), $this->savedText($ID));
        if (!$errors) return;

        msg(hsc($this->getLang('save_blocked')), -1);
        foreach ($errors as $error) {
            msg(hsc($error), -1);
        }
        $event->data = 'preview';
    }

    /**
     * POST lib/exe/ajax.php call=plugin_rfc_validate&id=...&prefix=...&wikitext=...&suffix=...
     * JSON list of errors the edit would add, empty when there are none
     */
    public function handleValidate(Event $event)
    {
        global $INPUT;

        if ($event->data !== 'plugin_rfc_validate') return;
        $event->preventDefault();
        $event->stopPropagation();

        $id = cleanID($INPUT->post->str('id'));
        if (auth_quickaclcheck($id) < AUTH_EDIT) {
            http_status(403);
            return;
        }

        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        $errors = [];
        if ($helper->isRfcPage($id)) {
            // the editor appends a dot to the prefix so trailing whitespace survives the form
            $prefix = substr(cleanText($INPUT->post->str('prefix')), 0, -1);
            $text = con($prefix, cleanText($INPUT->post->str('wikitext')), cleanText($INPUT->post->str('suffix')), true);
            /** @var helper_plugin_rfc_checker $checker */
            $checker = $this->loadHelper('rfc_checker');
            $errors = $checker->check($text, $this->savedText($id));
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($errors, JSON_UNESCAPED_UNICODE);
    }

    protected function savedText(string $id): ?string
    {
        return page_exists($id) ? rawWiki($id) : null;
    }

    /**
     * lib/exe/ajax.php?call=plugin_rfc[&status=Draft,Voting]
     */
    public function handleAjax(Event $event)
    {
        global $INPUT;

        if ($event->data !== 'plugin_rfc') return;
        $event->preventDefault();
        $event->stopPropagation();

        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        $rfcs = [];
        foreach ($helper->getEntries($helper->parseStatusList($INPUT->str('status'))) as $entry) {
            $rfcs[] = [
                'id' => $entry['id'],
                'url' => wl($entry['id'], [], true, '&'),
                'title' => $entry['title'],
                'status' => $entry['status'],
                'status_since' => date('c', $entry['status_since']),
                'version' => $entry['version'],
                'created' => $entry['created'],
                // emails are left out so the feed doesn't hand plain addresses to scrapers
                'authors' => array_column($entry['authors'], 'name'),
                'target' => $entry['target'],
                'discussion' => $entry['discussion'],
                'voting' => $entry['voting'],
                'implementation' => $entry['implementation'],
                'modified' => date('c', $entry['modified']),
            ];
        }

        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo json_encode(
            ['statuses' => helper_plugin_rfc::STATUSES, 'rfcs' => $rfcs],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }

    public function handleFeedOptions(Event $event)
    {
        global $conf;

        $opt = &$event->data['opt'];
        if ($opt['feed_mode'] !== 'rfc') return;

        // items are status changes, not revisions, so diffs and revision links make no sense
        $opt['item_content'] = 'abstract';
        $opt['link_to'] = 'current';
        $opt['show_summary'] = false;
        $opt['title'] = $conf['title'] . ' - ' . $this->getLang('feed_title');
    }

    /**
     * feed.php?mode=rfc[&status=Draft,Voting]: one item per RFC, dated by its last status change
     */
    public function handleFeedMode(Event $event)
    {
        global $INPUT;

        if ($event->data['opt']['feed_mode'] !== 'rfc') return;
        $event->preventDefault();
        $event->stopPropagation();

        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        $entries = $helper->getEntries($helper->parseStatusList($INPUT->str('status')));
        usort($entries, static fn($a, $b) => $b['status_since'] <=> $a['status_since']);

        foreach (array_slice($entries, 0, $event->data['opt']['items']) as $entry) {
            $event->data['data'][] = [
                'id' => $entry['id'],
                'title' => '[' . $entry['status'] . '] ' . $entry['title'],
                'date' => $entry['status_since'],
                'plugin_rfc_status' => $entry['status'],
            ];
        }
    }

    /**
     * Give every status change its own guid so feed readers show it as a new item
     */
    public function handleFeedItem(Event $event)
    {
        if (!isset($event->data['ditem']['plugin_rfc_status'])) return;

        $item = $event->data['item'];
        $item->guid = $item->link . '#' . rawurlencode($event->data['ditem']['plugin_rfc_status']) . '-' . $item->date;
        $item->category = $event->data['ditem']['plugin_rfc_status'];
    }
}
