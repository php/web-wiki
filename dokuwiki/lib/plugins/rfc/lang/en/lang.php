<?php

$lang['field_version'] = 'Version';
$lang['field_created'] = 'Date';
$lang['field_authors'] = 'Author';
$lang['field_status'] = 'Status';
$lang['field_target'] = 'Target Version';
$lang['field_discussion'] = 'Discussion';
$lang['field_voting'] = 'Voting';
$lang['field_implementation'] = 'Implementation';

$lang['status_missing'] = 'This RFC header has no status attribute.';
$lang['status_unknown'] = 'Unknown RFC status "%s".';
$lang['status_valid'] = 'Valid statuses: %s.';

$lang['column_title'] = 'RFC';
$lang['column_target'] = 'Target';
$lang['column_authors'] = 'Authors';
$lang['column_since'] = 'Since';

$lang['index_empty'] = 'No RFCs with this status.';
$lang['feed_rss'] = 'RSS feed';
$lang['feed_json'] = 'JSON';
$lang['feed_title'] = 'RFC status changes';

$lang['error_line'] = 'Line %d: %s';
$lang['error_attribute'] = 'Unknown attribute "%s". Known attributes: %s.';
$lang['error_target'] = 'Invalid target "%s". Use versions like "8.4" or "8.4 (deprecation), 9.0 (removal)".';
$lang['error_created'] = 'Invalid date "%s". Use YYYY-MM-DD.';
$lang['error_url'] = 'The %s attribute must be an http(s) URL, got "%s".';
$lang['error_level'] = 'Invalid level "%s". Use a number from 1 to 5.';
$lang['error_feeds'] = 'Invalid feeds value "%s". Use "yes" or "no".';
$lang['error_malformed'] = 'Malformed <%s> tag. Write attributes as name="value" (or name=\'value\' when the value contains a double quote) and close it with />.';
$lang['error_multiple'] = 'A page may contain only one <rfc> header.';
$lang['save_blocked'] = 'The page was not saved because its RFC tags have errors:';

$lang['js']['save_blocked'] = $lang['save_blocked'];
