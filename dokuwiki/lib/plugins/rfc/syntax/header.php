<?php

use dokuwiki\Extension\SyntaxPlugin;

/**
 * <rfc status="Draft" target="8.6" .../> header with structured RFC metadata
 *
 * @license GPL 2 (http://www.gnu.org/licenses/gpl.html)
 */
class syntax_plugin_rfc_header extends SyntaxPlugin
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
            helper_plugin_rfc::HEADER_PATTERN,
            $mode,
            'plugin_rfc_header'
        );
    }

    /** @inheritdoc */
    public function handle($match, $state, $pos, Doku_Handler $handler)
    {
        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        return $helper->parseHeader($match);
    }

    /** @inheritdoc */
    public function render($format, Doku_Renderer $renderer, $data)
    {
        // instruction caches outlive plugin upgrades, so older cached data may lack newer keys
        $data += array_fill_keys(helper_plugin_rfc::FIELDS, '') + ['status' => null, 'errors' => []];
        foreach (['target', 'authors'] as $listField) {
            if (!is_array($data[$listField])) $data[$listField] = [];
        }

        if ($format === 'metadata') {
            /** @var Doku_Renderer_metadata $renderer */
            $this->renderMetadata($renderer, $data);
            return true;
        }
        if ($format === 'xhtml') {
            /** @var Doku_Renderer_xhtml $renderer */
            $this->renderXhtml($renderer, $data);
            return true;
        }
        return false;
    }

    protected function renderMetadata(Doku_Renderer_metadata $renderer, array $data): void
    {
        global $ID;

        if ($data['status'] === null) return;

        $rfc = $data;
        unset($rfc['errors']);
        $renderer->meta['plugin_rfc'] = $rfc;

        $previous = $renderer->persistent['plugin_rfc_status'] ?? null;
        if (($previous['status'] ?? null) !== $data['status']) {
            $since = @filemtime(wikiFN($ID)) ?: time();
            $renderer->persistent['plugin_rfc_status'] = ['status' => $data['status'], 'since' => $since];
            $renderer->meta['plugin_rfc_status'] = $renderer->persistent['plugin_rfc_status'];
        }
    }

    protected function renderXhtml(Doku_Renderer_xhtml $renderer, array $data): void
    {
        /** @var helper_plugin_rfc $helper */
        $helper = $this->loadHelper('rfc');
        if ($data['errors']) {
            $renderer->doc .= $helper->renderErrors($data['errors']);
        }
        if ($data['status'] === null) return;

        $rows = [];
        if ($data['version'] !== '') $rows['version'] = hsc($data['version']);
        if ($data['created'] !== '') $rows['created'] = hsc($data['created']);
        if ($data['authors']) $rows['authors'] = $this->formatAuthors($renderer, $data['authors']);
        $rows['status'] = '<span class="plugin_rfc_status plugin_rfc_status_' . $this->statusClass($data['status'])
            . '">' . hsc($data['status']) . '</span>';
        if ($data['target']) $rows['target'] = hsc($helper->formatTargets($data['target']));
        if ($data['discussion'] !== '') $rows['discussion'] = $this->formatLinkOrText($renderer, $data['discussion']);
        if ($data['voting'] !== '') $rows['voting'] = $this->formatLinkOrText($renderer, $data['voting']);
        if ($data['implementation'] !== '') {
            $rows['implementation'] = $this->formatLinkOrText($renderer, $data['implementation']);
        }

        $renderer->doc .= '<dl class="plugin_rfc_header">';
        foreach ($rows as $key => $html) {
            $renderer->doc .= '<dt>' . hsc($this->getLang('field_' . $key)) . '</dt><dd>' . $html . '</dd>';
        }
        $renderer->doc .= '</dl>';
    }

    protected function formatAuthors(Doku_Renderer_xhtml $renderer, array $authors): string
    {
        $html = [];
        foreach ($authors as $author) {
            $html[] = $author['email'] !== ''
                ? $renderer->emaillink($author['email'], $author['name'], true)
                : hsc($author['name']);
        }
        return implode(', ', $html);
    }

    protected function formatLinkOrText(Doku_Renderer_xhtml $renderer, string $value): string
    {
        if ($this->loadHelper('rfc')->isUrl($value)) {
            return $renderer->externallink($value, null, true);
        }
        return hsc($value);
    }

    protected function statusClass(string $status): string
    {
        return str_replace(' ', '_', strtolower($status));
    }
}
