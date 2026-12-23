<?php
declare(strict_types=1);
defined('KFP_APP') || exit;
require_once __DIR__ . '/api.php';
require_once __DIR__ . '/messages.php';

function day_datetime(string $value): string {
    $value = str_replace('T', ' ', $value);
    if (strlen($value) === 16) $value .= ':00';
    $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value);
    if (!$date || $date->format('Y-m-d H:i:s') !== $value) throw new RuntimeException('Enter a valid date and time.');
    return $value;
}
function positive_id(string $value): int {
    if (!preg_match('/^[1-9][0-9]{0,9}$/D', $value)) throw new RuntimeException('Invalid record ID.');
    return (int)$value;
}
function day_values(array $values, array $dayNames): array {
    [$day, $year, $start, $end] = array_map('trim', $values);
    $start = day_datetime($start);
    $end = day_datetime($end);
    if (!in_array($day, $dayNames, true) || !preg_match('/^[0-9]{4}$/D', $year) || (int)$year < 1 || $start >= $end) throw new RuntimeException('Enter a valid day, four-digit year, and time range.');
    return [$day, $year, $start, $end];
}
$dayNames = ['1 - Vrijdag', '2 - Zaterdag', '3 - Zondag', '4 - Maandag', '5 - Dinsdag', '6 - Woensdag', '7 - Donderdag', '8 - Vrijdag', '9 - Zaterdag', '10 - Zondag'];
$schemas = [
    'streams' => ['table' => 'streams', 'id' => 'streamId', 'fields' => ['streamType' => 'Type', 'channelId' => 'Channel', 'endpointUrl' => 'Endpoint URL', 'isLive' => 'Live']],
    'channels' => ['table' => 'channels', 'id' => 'channelId', 'fields' => ['channelName' => 'Name']],
    'days' => ['table' => 'dayConfiguration', 'id' => 'dayId', 'fields' => ['dayName' => 'Day', 'year' => 'Year', 'dayStart' => 'Start', 'dayEnd' => 'End']],
];
$permission = $page === 'push' ? 'push.send' : $page . '.view';
require_permission($user, $permission);
$error = '';
try {
    $broadcast = null;
    if ($page !== 'push') {
        $config = json_decode(setting($portal, 'broadcast_db'), true);
        if (!is_array($config)) throw new RuntimeException('A portal administrator must configure the broadcast database first.');
        $broadcast = db($config);
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('action') !== 'logout') {
        $action = input('action');
        if ($page === 'messages' && input('delete_message') !== '') $action = 'delete_message';
        if ($page === 'push' && $action === 'send') {
            $message = input('message');
            $title = input('title');
            $id = input('id');
            $url = setting($portal, 'api_url');
            $path = setting($portal, 'message_path');
            $titlePath = setting($portal, 'title_path') ?: 'title';
            $idPath = setting($portal, 'id_path') ?: 'id';
            $method = setting($portal, 'api_method') ?: 'POST';
            if (!$url || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $path)) throw new RuntimeException('An administrator must configure the push endpoint and message field.');
            $url = api_push_url($url, input('topic'));
            api_validate_push($method, $path, $titlePath, $idPath);
            $payload = api_push_payload($message, $title, $path, $titlePath, $id, $idPath);
            $headers = ['Content-Type: application/json', 'Accept: application/json'];
            $headers = array_merge($headers, api_auth_headers(api_auth_settings($portal)));
            $curl = curl_init($url);
            curl_setopt_array($curl, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR), CURLOPT_HTTPHEADER => $headers, CURLOPT_WRITEFUNCTION => static fn($handle, $data) => strlen($data), CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
            $result = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            $curlError = curl_errno($curl);
            curl_close($curl);
            if ($result === false || $status < 200 || $status >= 300) {
                error_log('Push request failed: cURL error ' . $curlError . ', HTTP status ' . $status);
                throw new RuntimeException('Push request failed. Check the endpoint and server logs.');
            }
        } elseif (isset($schemas[$page]) && $action === 'save') {
            require_permission($user, $page . '.manage');
            $schema = $schemas[$page];
            $id = input('id') === '' ? 0 : positive_id(input('id'));
            if ($page === 'channels') {
                $name = input('channelName');
                if ($name === '' || strlen($name) > 255) throw new RuntimeException('Enter a channel name of up to 255 bytes.');
                $values = [$name];
                $columns = ['channelName'];
            } elseif ($page === 'streams') {
                $type = input('streamType');
                $channel = positive_id(input('channelId'));
                $endpoint = input('endpointUrl');
                $live = input('isLive');
                if (!in_array($type, ['RAW', 'RTMP', 'Embed'], true) || $endpoint === '' || strlen($endpoint) > 65535 || !in_array($live, ['0', '1'], true)) throw new RuntimeException('Enter valid stream details.');
                if ($id) {
                    $stmt = $broadcast->prepare('SELECT isLive FROM streams WHERE streamId = ?');
                    $stmt->execute([$id]);
                    $current = $stmt->fetchColumn();
                    if ($current === false) throw new RuntimeException('Stream not found.');
                    if ((string)$current !== $live) require_permission($user, 'streams.live');
                } elseif ($live === '1') {
                    require_permission($user, 'streams.live');
                }
                $columns = ['streamType', 'channelId', 'endpointUrl', 'isLive'];
                $values = [$type, $channel, $endpoint, $live];
            } else {
                $columns = ['dayName', 'year', 'dayStart', 'dayEnd'];
                $values = day_values([input('dayName'), input('year'), input('dayStart'), input('dayEnd')], $dayNames);
            }
            if ($id) {
                $assignments = implode(', ', array_map(fn($column) => "`$column` = ?", $columns));
                $stmt = $broadcast->prepare("UPDATE `{$schema['table']}` SET $assignments WHERE `{$schema['id']}` = ?");
                $stmt->execute([...$values, $id]);
            } else {
                $columnSql = implode(', ', array_map(fn($column) => "`$column`", $columns));
                $stmt = $broadcast->prepare("INSERT INTO `{$schema['table']}` ($columnSql) VALUES (" . placeholders($values) . ')');
                $stmt->execute($values);
            }
        } elseif (isset($schemas[$page]) && $action === 'delete') {
            require_permission($user, $page . '.manage');
            $ids = id_list($_POST['ids'] ?? []);
            $schema = $schemas[$page];
            $stmt = $broadcast->prepare("DELETE FROM `{$schema['table']}` WHERE `{$schema['id']}` IN (" . placeholders($ids) . ')');
            $stmt->execute($ids);
        } elseif ($page === 'streams' && in_array($action, ['live', 'offline'], true)) {
            require_permission($user, 'streams.live');
            $ids = id_list($_POST['ids'] ?? []);
            $stmt = $broadcast->prepare('UPDATE streams SET isLive = ? WHERE streamId IN (' . placeholders($ids) . ')');
            $stmt->execute([$action === 'live' ? 1 : 0, ...$ids]);
        } elseif ($page === 'days' && $action === 'batch_add') {
            require_permission($user, 'days.manage');
            $lines = preg_split('/\R/', input('batch_days'));
            if (!$lines || count($lines) > 500) throw new RuntimeException('Enter between 1 and 500 days.');
            $days = [];
            foreach ($lines as $line) {
                if (trim($line) === '') continue;
                $parts = explode(',', $line);
                if (count($parts) !== 4) throw new RuntimeException('Each day must have a name, year, start and end separated by commas.');
                $days[] = day_values($parts, $dayNames);
            }
            if (!$days) throw new RuntimeException('Enter at least one day.');
            $broadcast->beginTransaction();
            $stmt = $broadcast->prepare('INSERT INTO dayConfiguration (dayName, year, dayStart, dayEnd) VALUES (?, ?, ?, ?)');
            foreach ($days as $day) $stmt->execute($day);
            $broadcast->commit();
        } elseif ($page === 'days' && $action === 'batch_update') {
            require_permission($user, 'days.manage');
            $ids = id_list($_POST['ids'] ?? []);
            $updates = [];
            $day = input('batch_dayName');
            if ($day !== '') {
                if (!in_array($day, $dayNames, true)) throw new RuntimeException('Enter a valid day name.');
                $updates['dayName'] = $day;
            }
            $year = input('batch_year');
            if ($year !== '') {
                if (!preg_match('/^[0-9]{4}$/D', $year) || (int)$year < 1) throw new RuntimeException('Enter a valid year.');
                $updates['year'] = $year;
            }
            foreach (['dayStart', 'dayEnd'] as $field) if (input('batch_' . $field) !== '') $updates[$field] = day_datetime(input('batch_' . $field));
            if (!$updates) throw new RuntimeException('Enter at least one batch value.');
            $broadcast->beginTransaction();
            $stmt = $broadcast->prepare('SELECT dayStart, dayEnd FROM dayConfiguration WHERE dayId IN (' . placeholders($ids) . ') FOR UPDATE');
            $stmt->execute($ids);
            foreach ($stmt->fetchAll() as $row) {
                if (($updates['dayStart'] ?? $row['dayStart']) >= ($updates['dayEnd'] ?? $row['dayEnd'])) throw new RuntimeException('Each day must end after it starts.');
            }
            $assignments = implode(', ', array_map(fn($column) => "`$column` = ?", array_keys($updates)));
            $stmt = $broadcast->prepare("UPDATE dayConfiguration SET $assignments WHERE dayId IN (" . placeholders($ids) . ')');
            $stmt->execute([...array_values($updates), ...$ids]);
            $broadcast->commit();
        } elseif ($page === 'parking' && in_array($action, ['open', 'closed'], true)) {
            require_permission($user, 'parking.manage');
            $ids = id_list($_POST['ids'] ?? []);
            $stmt = $broadcast->prepare('UPDATE parkingData SET `open` = ? WHERE id IN (' . placeholders($ids) . ')');
            $stmt->execute([$action === 'open' ? 1 : 0, ...$ids]);
        } elseif ($page === 'messages' && $action === 'redact') {
            require_permission($user, 'messages.redact');
            $text = (string)($_POST['messageText'] ?? '');
            if (strlen($text) > 65535) throw new RuntimeException('Message is too long.');
            $stmt = $broadcast->prepare('UPDATE messages SET messageText = ? WHERE messageId = ?');
            $stmt->execute([$text, positive_id(input('id'))]);
        } elseif ($page === 'messages' && in_array($action, ['delete', 'delete_message'], true)) {
            require_permission($user, 'messages.delete');
            $ids = $action === 'delete_message' ? [positive_id(input('delete_message'))] : id_list($_POST['ids'] ?? []);
            $stmt = $broadcast->prepare('DELETE FROM messages WHERE messageId IN (' . placeholders($ids) . ')');
            $stmt->execute($ids);
        } else {
            throw new RuntimeException('Invalid action.');
        }
        flash($page === 'push' ? 'Push notification sent.' : 'Changes saved.');
        if ($page === 'messages' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
            header('Content-Type: application/json');
            echo json_encode(['redirect' => 'index.php?page=messages'], JSON_THROW_ON_ERROR);
            return;
        }
        redirect($page);
    }
} catch (Throwable $e) {
    if (isset($broadcast) && $broadcast && $broadcast->inTransaction()) $broadcast->rollBack();
    error_log(get_class($e) . ': ' . $e->getMessage());
    $error = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'Operation failed. Check the integration settings and whether records are in use.';
}
if ($error) {
    echo '<p class="error">' . h($error) . '</p>';
    if ($page === 'messages' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') return;
}
if ($page === 'push') {
    echo '<h1>Send push notification</h1><p>The title and message are required. The optional ID enables deeplinking. These fields are sent in the JSON body; the topic is sent as a query parameter.</p><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="send"><label>Title <input name="title" maxlength="200" required value="' . h(input('title')) . '"></label><label>Message <textarea name="message" maxlength="4000" required>' . h(input('message')) . '</textarea></label><label>ID (optional, for deeplinking) <input name="id" maxlength="200" value="' . h(input('id')) . '"></label><label>Topic <select name="topic" required>';
    foreach (API_PUSH_TOPICS as $value => $label) {
        echo '<option value="' . h($value) . '"' . ((input('topic') ?: 'general') === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><button>Send notification</button></form>';
    return;
}
if (!$broadcast) return;
try {
    $messageEdit = null;
    if ($page === 'messages' && isset($_GET['edit']) && allowed($user, 'messages.redact')) {
        $messageEdit = message_edit_record($broadcast, is_string($_GET['edit']) ? $_GET['edit'] : '');
    }
    if ($page === 'messages' && ($_GET['form_only'] ?? '') === '1') {
        require_permission($user, 'messages.redact');
        if (!$messageEdit) throw new RuntimeException('Select a message to edit.');
        message_edit_form($messageEdit, allowed($user, 'messages.delete'));
        return;
    }
    if (isset($schemas[$page])) {
        $schema = $schemas[$page];
        $order = $page === 'days' ? 'CAST(`dayName` AS UNSIGNED) ASC, `dayName` ASC, `dayId` ASC' : "`{$schema['id']}`";
        $rows = $broadcast->query("SELECT * FROM `{$schema['table']}` ORDER BY $order")->fetchAll();
    } elseif ($page === 'messages') {
        $messageList = message_list($broadcast, $_GET);
        $rows = $messageList['rows'];
    } else {
        $rows = $broadcast->query('SELECT id, garageName, `open`, capacity, vacantSpaces FROM parkingData ORDER BY garageName')->fetchAll();
    }
    $channels = $page === 'streams' ? $broadcast->query('SELECT channelId, channelName FROM channels ORDER BY channelName')->fetchAll() : [];
} catch (Throwable $e) {
    error_log((string)$e);
    echo '<p class="error">' . h($e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'Unable to load records. Check the broadcast database schema.') . '</p>';
    return;
}
$titles = ['streams' => 'Streams', 'channels' => 'Channels', 'days' => 'Day configuration', 'messages' => 'Messages', 'parking' => 'Parking garages'];
echo '<h1>' . h($titles[$page]) . '</h1>';
if ($page === 'messages') {
    message_list_controls($messageList);
    message_list_pagination($messageList);
}
$selectable = ($page === 'streams' && (allowed($user, 'streams.live') || allowed($user, 'streams.manage'))) || (in_array($page, ['channels', 'days'], true) && allowed($user, $page . '.manage')) || ($page === 'parking' && allowed($user, 'parking.manage')) || ($page === 'messages' && allowed($user, 'messages.delete'));
if ($selectable) echo '<form method="post">' . csrf_field();
echo '<p class="table-hint">' . icon('left') . ' Scroll to see all columns ' . icon('right') . '</p><div class="table-wrap"><table data-list' . ($page === 'messages' ? ' data-message-list class="message-list' . ($selectable ? ' message-selectable' : '') . '"' : '') . '><thead><tr>';
if ($selectable) echo '<th><input type="checkbox" class="select-all" aria-label="Select all records"></th>';
$idField = $schema['id'] ?? ($page === 'messages' ? 'messageId' : 'id');
$fields = isset($schema) ? $schema['fields'] : ($page === 'messages' ? MESSAGE_COLUMNS : ['garageName' => 'Garage', 'open' => 'Open', 'capacity' => 'Capacity', 'vacantSpaces' => 'Vacant']);
foreach ($fields as $key => $label) echo '<th' . ($page === 'messages' ? ' class="message-' . h($key) . '"' : '') . '>' . h($label) . '</th>';
$canEdit = (isset($schema) && allowed($user, $page . '.manage')) || ($page === 'messages' && allowed($user, 'messages.redact'));
$canDeleteMessage = $page === 'messages' && allowed($user, 'messages.delete');
if ($canEdit || $canDeleteMessage) echo '<th class="record-actions">Action</th>';
echo '</tr></thead><tbody>';
foreach ($rows as $row) {
    $id = (int)$row[$idField];
    echo '<tr>';
    if ($selectable) echo '<td><input type="checkbox" name="ids[]" value="' . $id . '" aria-label="Select record ' . $id . '"></td>';
    foreach ($fields as $key => $label) {
        $value = $row[$key];
        if ($key === 'isLive' || $key === 'open') $value = (int)$value ? 'Yes' : 'No';
        if ($page === 'streams' && $key === 'channelId') foreach ($channels as $channel) if ((int)$channel['channelId'] === (int)$value) $value = $channel['channelName'];
        if ($page === 'messages') {
            echo '<td class="message-' . h($key) . '"><span class="message-value">' . h($value) . '</span></td>';
        } else {
            echo '<td>' . h($value) . '</td>';
        }
    }
    if ($canEdit || $canDeleteMessage) {
        echo '<td class="record-actions"><div class="row-actions">';
        if ($canEdit) echo '<a class="icon-button" href="' . h($page === 'messages' ? message_list_url($messageList, ['edit' => $id]) : '?page=' . $page . '&edit=' . $id) . '" aria-label="Edit record ' . $id . '" title="Edit">' . icon('edit') . '</a>';
        if ($canDeleteMessage) echo '<button class="danger icon-button" name="delete_message" value="' . $id . '" aria-label="Delete message ' . $id . '" title="Delete message">' . icon('delete') . '</button>';
        echo '</div></td>';
    }
    echo '</tr>';
}
if (!$rows) echo '<tr><td colspan="10">No records found.</td></tr>';
echo '</tbody></table></div>';
if ($selectable) {
    echo '<div class="actions">';
    if ($page === 'streams' && allowed($user, 'streams.live')) echo '<button class="success" name="action" value="live">' . icon('live') . ' Go live</button><button class="warning" name="action" value="offline">' . icon('stop') . ' Go offline</button>';
    if ($page === 'parking') echo '<button class="success" name="action" value="open">' . icon('check') . ' Open garages</button><button class="warning" name="action" value="closed">' . icon('close') . ' Close garages</button>';
    if (isset($schema) && allowed($user, $page . '.manage')) echo '<button class="danger" name="action" value="delete" aria-label="Delete selected records" title="Delete selected records">' . icon('delete') . ' Delete selected records</button>';
    if ($page === 'messages') echo '<button class="danger" name="action" value="delete" aria-label="Delete selected messages" title="Delete selected messages">' . icon('delete') . ' Delete selected messages</button>';
    echo '</div>';
    if ($page === 'days') {
        echo '<fieldset data-batch-update><legend>Update selected days</legend><p>Only filled fields change.</p><label>Day <select name="batch_dayName"><option value="">Keep existing</option>';
        foreach ($dayNames as $day) echo '<option value="' . h($day) . '">' . h($day) . '</option>';
        echo '</select></label><label>Year <input type="number" name="batch_year" min="1000" max="9999"></label><label>Start <input type="datetime-local" name="batch_dayStart" step="1"></label><label>End <input type="datetime-local" name="batch_dayEnd" step="1"></label><button name="action" value="batch_update">Update selected</button></fieldset>';
    }
    echo '</form>';
}
$edit = $messageEdit;
foreach ($rows as $row) if ((int)$row[$idField] === (int)($_GET['edit'] ?? 0)) $edit = $row;
if ($page === 'messages') message_list_pagination($messageList);
if (isset($schema) && allowed($user, $page . '.manage')) {
    echo '<h2>' . ($edit ? 'Edit' : 'Add') . ' ' . h(rtrim($page, 's')) . '</h2><form method="post" data-record-form>' . csrf_field() . '<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="' . h($edit[$schema['id']] ?? '') . '">';
    foreach ($schema['fields'] as $key => $label) {
        $value = $edit[$key] ?? '';
        echo '<label>' . h($label) . ' ';
        if ($key === 'channelId' || $key === 'streamType' || $key === 'dayName' || $key === 'isLive') {
            $options = $key === 'channelId' ? array_column($channels, 'channelName', 'channelId') : ($key === 'streamType' ? array_combine(['RAW', 'RTMP', 'Embed'], ['RAW', 'RTMP', 'Embed']) : ($key === 'dayName' ? array_combine($dayNames, $dayNames) : ['0' => 'No', '1' => 'Yes']));
            if ($key === 'isLive' && !allowed($user, 'streams.live')) {
                echo '<input type="hidden" name="isLive" value="' . h($edit['isLive'] ?? '0') . '">' . ((int)($edit['isLive'] ?? 0) ? 'Yes' : 'No');
            } else {
                echo '<select name="' . h($key) . '" required>';
                foreach ($options as $option => $text) echo '<option value="' . h($option) . '"' . ((string)$value === (string)$option ? ' selected' : '') . '>' . h($text) . '</option>';
                echo '</select>';
            }
        } else {
            $type = in_array($key, ['dayStart', 'dayEnd'], true) ? 'datetime-local' : ($key === 'year' ? 'number' : 'text');
            if ($type === 'datetime-local') $value = str_replace(' ', 'T', (string)$value);
            echo '<input name="' . h($key) . '" type="' . $type . '" value="' . h($value) . '" required' . ($type === 'datetime-local' ? ' step="1"' : '') . ($key === 'year' ? ' min="1" max="9999"' : '') . '>';
        }
        echo '</label>';
    }
    echo '<button>Save</button></form>';
    if ($page === 'days') echo '<h2>Add multiple days</h2><form method="post" data-batch-form>' . csrf_field() . '<input type="hidden" name="action" value="batch_add"><p>Enter one day per line: day name, year, start, end. Use the day names from the single-day form and 24-hour date-times.</p><label>Days <textarea name="batch_days" required placeholder="1 - Vrijdag, 2027, 2027-07-16 10:00, 2027-07-16 12:00&#10;2 - Zaterdag, 2027, 2027-07-17 10:00, 2027-07-17 12:00"></textarea></label><button>Add days</button></form>';
} elseif ($page === 'messages' && $edit && allowed($user, 'messages.redact')) {
    message_edit_form($edit, $canDeleteMessage);
}
