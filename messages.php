<?php
declare(strict_types=1);
defined('KFP_APP') || exit;

const MESSAGE_COLUMNS = ['dateSent' => 'Sent', 'senderName' => 'Sender', 'emailAddress' => 'Email', 'phoneNumber' => 'Phone', 'messageText' => 'Message'];

function message_list(PDO $db, array $query): array {
    $search = $query['q'] ?? '';
    $order = $query['order'] ?? 'dateSent:desc';
    $size = $query['per_page'] ?? '25';
    $page = $query['p'] ?? '1';
    if (!is_string($search) || strlen($search) > 200 || !is_string($order) || !is_string($size) || !in_array($size, ['25', '50', '100'], true) || !is_string($page) || !preg_match('/^[1-9][0-9]{0,8}$/D', $page)) {
        throw new RuntimeException('Invalid message search or pagination options.');
    }
    $sort = explode(':', $order);
    if (count($sort) !== 2 || !isset(MESSAGE_COLUMNS[$sort[0]]) || !in_array($sort[1], ['asc', 'desc'], true)) {
        throw new RuntimeException('Select a valid message ordering.');
    }
    $search = trim($search);
    $where = '';
    $parameters = [];
    if ($search !== '') {
        $where = ' WHERE ' . implode(' OR ', array_map(static fn($field) => "`$field` LIKE ? ESCAPE '!'", array_keys(MESSAGE_COLUMNS)));
        $term = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $parameters = array_fill(0, count(MESSAGE_COLUMNS), $term);
    }
    $count = $db->prepare('SELECT COUNT(*) FROM messages' . $where);
    $count->execute($parameters);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / (int)$size));
    $page = min((int)$page, $pages);
    $offset = ($page - 1) * (int)$size;
    $direction = strtoupper($sort[1]);
    $statement = $db->prepare('SELECT messageId, dateSent, senderName, emailAddress, phoneNumber, messageText FROM messages' . $where . " ORDER BY `{$sort[0]}` $direction, messageId $direction LIMIT " . (int)$size . ' OFFSET ' . $offset);
    $statement->execute($parameters);
    return ['rows' => $statement->fetchAll(), 'q' => $search, 'order' => $order, 'per_page' => (int)$size, 'p' => $page, 'pages' => $pages, 'total' => $total];
}

function message_list_url(array $list, array $changes = []): string {
    return '?' . http_build_query(array_merge(['page' => 'messages', 'q' => $list['q'], 'order' => $list['order'], 'per_page' => $list['per_page'], 'p' => $list['p']], $changes), '', '&', PHP_QUERY_RFC3986);
}

function message_list_controls(array $list): void {
    echo '<section class="list-toolbar" data-message-controls aria-label="List controls"><form method="get"><input type="hidden" name="page" value="messages"><div class="list-controls" id="message-filters"><label>' . icon('search') . ' Search all messages<input type="search" name="q" maxlength="200" value="' . h($list['q']) . '"></label><label>' . icon('sort') . ' Order by<select name="order">';
    foreach (MESSAGE_COLUMNS as $field => $label) {
        foreach (['asc' => 'Ascending', 'desc' => 'Descending'] as $direction => $text) {
            $value = $field . ':' . $direction;
            echo '<option value="' . h($value) . '"' . ($list['order'] === $value ? ' selected' : '') . '>' . h($label . ' ' . $text) . '</option>';
        }
    }
    echo '</select></label><label>Rows per page<select name="per_page">';
    foreach ([25, 50, 100] as $size) echo '<option value="' . $size . '"' . ($list['per_page'] === $size ? ' selected' : '') . '>' . $size . '</option>';
    echo '</select></label><button>Apply</button><a class="button-link" href="?page=messages">Reset filters</a></div></form><p class="list-count" data-message-count role="status">' . $list['total'] . ' matching messages</p></section>';
}

function message_list_pagination(array $list): void {
    $start = $list['total'] ? ($list['p'] - 1) * $list['per_page'] + 1 : 0;
    $end = min($list['p'] * $list['per_page'], $list['total']);
    echo '<nav class="list-pagination message-pagination" aria-label="Message pagination">';
    if ($list['p'] > 1) echo '<a class="button-link" rel="prev" href="' . h(message_list_url($list, ['p' => $list['p'] - 1])) . '">' . icon('left') . ' Previous</a>';
    else echo '<span class="button-link" aria-disabled="true">' . icon('left') . ' Previous</span>';
    echo '<span role="status">Page ' . $list['p'] . ' of ' . $list['pages'] . ' · Showing ' . $start . '–' . $end . ' of ' . $list['total'] . '</span>';
    if ($list['p'] < $list['pages']) echo '<a class="button-link" rel="next" href="' . h(message_list_url($list, ['p' => $list['p'] + 1])) . '">Next ' . icon('right') . '</a>';
    else echo '<span class="button-link" aria-disabled="true">Next ' . icon('right') . '</span>';
    echo '</nav>';
}

function message_edit_record(PDO $db, string $id): array {
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $id)) throw new RuntimeException('Invalid message ID.');
    $statement = $db->prepare('SELECT messageId, messageText FROM messages WHERE messageId = ?');
    $statement->execute([(int)$id]);
    $record = $statement->fetch();
    if (!$record) throw new RuntimeException('Message not found. It may have been deleted.');
    return $record;
}

function message_edit_form(array $edit, bool $canDelete): void {
    echo '<h2>Redact message #' . (int)$edit['messageId'] . '</h2><form method="post" data-record-form>' . csrf_field() . '<input type="hidden" name="action" value="redact"><input type="hidden" name="id" value="' . (int)$edit['messageId'] . '"><label>Message <textarea name="messageText">' . h($edit['messageText']) . '</textarea></label><button>Save redaction</button>';
    if ($canDelete) echo '<button class="danger icon-button" name="delete_message" value="' . (int)$edit['messageId'] . '" aria-label="Delete message" title="Delete message">' . icon('delete') . '</button>';
    echo '</form>';
}
