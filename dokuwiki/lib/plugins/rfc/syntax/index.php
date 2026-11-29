<?php

use dokuwiki\Extension\SyntaxPlugin;

/**
 * <rfcindex status="Draft,Voting" level="2" /> lists RFCs generated from their <rfc .../> headers
 *
 * @license GPL 2 (http://www.gnu.org/licenses/gpl.html)
 */
class syntax_plugin_rfc_index extends SyntaxPlugin
{
    /** @inheritdoc */
    public function getType()
    {
        return 'substition';
    }

    /** @inheritdoc */
    public function getPType()
    {
        return 'block';
    }

    /** @inheritdoc */
    public function getSort()
    {
        return 160;
    }

    /** @inheritdoc */
    public function connectTo($mode)
    {
        $this->Lexer->addSpecialPattern(
            helper_plugin_rfc::INDEX_PATTERN,
            $mode,
            'plugin_rfc_index'
        );
    }

    /** @inheritdoc */
    public function handle($match, $state, $pos, Doku_Handler $handler)
    {
        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        return $helper->parseIndex($match);
    }

    /** @inheritdoc */
    public function render($format, Doku_Renderer $renderer, $data)
    {
        // instruction caches outlive plugin upgrades, so older cached data may lack newer keys
        $data += ['statuses' => [], 'level' => 2, 'feeds' => true, 'errors' => []];

        if ($format === 'metadata') {
            // lets the action plugin tie this page's cache to wiki-wide changes
            $renderer->meta['plugin_rfc_index'] = true;
            return true;
        }
        if ($format !== 'xhtml') return false;

        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        $groups = $helper->groupByStatus($helper->getEntries($data['statuses']));

        if ($data['errors']) {
            $renderer->doc .= $helper->renderErrors($data['errors']);
        }

        if ($data['feeds']) {
            $renderer->doc .= $this->feedLinks($data['statuses']);
        }

        if (!$groups) {
            $renderer->doc .= '<p class="plugin_rfc_empty">' . hsc($this->getLang('index_empty')) . '</p>';
            return true;
        }

        foreach ($groups as $status => $entries) {
            // hand-built headings: Doku_Renderer_xhtml::header() would add section edit buttons for text that isn't in the page
            $hid = $renderer->_headerToLink($status, true);
            $renderer->toc_additem($hid, $status, $data['level']);
            $renderer->doc .= '<h' . $data['level'] . ' id="' . $hid . '">' . hsc($status) . '</h' . $data['level'] . '>';
            $this->renderTable($renderer, $entries);
        }
        return true;
    }

    protected function renderTable(Doku_Renderer_xhtml $renderer, array $entries): void
    {
        $renderer->doc .= '<div class="table"><table class="inline plugin_rfc_index"><thead><tr>';
        foreach (['title', 'target', 'authors', 'since'] as $column) {
            $renderer->doc .= '<th>' . hsc($this->getLang('column_' . $column)) . '</th>';
        }
        $renderer->doc .= '</tr></thead><tbody>';

        foreach ($entries as $entry) {
            $authors = implode(', ', array_column($entry['authors'], 'name'));
            $target = $this->loadHelper('rfc')->formatTargets($entry['target']);
            $renderer->doc .= '<tr>'
                . '<td>' . $renderer->internallink($entry['id'], $entry['title'], null, true) . '</td>'
                . '<td>' . hsc($target) . '</td>'
                . '<td>' . hsc($authors) . '</td>'
                . '<td>' . hsc(date('Y-m-d', $entry['status_since'])) . '</td>'
                . '</tr>';
        }
        $renderer->doc .= '</tbody></table></div>';
    }

    protected function feedLinks(array $statuses): string
    {
        $params = $statuses ? ['status' => implode(',', $statuses)] : [];
        $rss = DOKU_BASE . 'feed.php?' . buildURLparams(['mode' => 'rfc'] + $params, '&amp;');
        $json = DOKU_BASE . 'lib/exe/ajax.php?' . buildURLparams(['call' => 'plugin_rfc'] + $params, '&amp;');

        return '<p class="plugin_rfc_feeds">'
            . '<a href="' . $rss . '" class="urlextern" rel="alternate" type="application/rss+xml">'
            . hsc($this->getLang('feed_rss')) . '</a> · '
            . '<a href="' . $json . '" class="urlextern" rel="alternate" type="application/json">'
            . hsc($this->getLang('feed_json')) . '</a>'
            . '</p>';
    }
}
