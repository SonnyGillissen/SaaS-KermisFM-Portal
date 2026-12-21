<?php
declare(strict_types=1);
define('KFP_APP', true);
require_once __DIR__ . '/../messages.php';

function expect(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function h($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function icon(string $name): string {
    return '<svg aria-hidden="true"><use href="icons.svg#' . h($name) . '"></use></svg>';
}
function pagination_document(array $list): DOMDocument {
    ob_start();
    message_list_pagination($list);
    $html = ob_get_clean();
    $document = new DOMDocument();
    expect($document->loadXML('<root>' . $html . '</root>'), 'Pagination markup is invalid.');
    return $document;
}
class MessageTestPDO extends PDO {
    public array $queries = [];
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }
}
$db = new MessageTestPDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE messages (messageId INTEGER PRIMARY KEY, dateSent TEXT, senderName TEXT, emailAddress TEXT, phoneNumber TEXT, messageText TEXT)');
$insert = $db->prepare('INSERT INTO messages VALUES (?, ?, ?, ?, ?, ?)');
for ($id = 1; $id <= 135; $id++) {
    $insert->execute([$id, '2026-07-01 10:00:00', sprintf('Sender %03d', $id), $id === 2 ? 'special@example.com' : '', $id === 3 ? 'unique-phone' : '', $id === 1 ? 'Literal 100%_! match' : 'Message ' . $id]);
}
$db->queries = [];
$list = message_list($db, []);
expect(count($list['rows']) === 25 && $list['rows'][0]['messageId'] === 135 && $list['rows'][24]['messageId'] === 111, 'Default retrieval must load only 25 newest messages with stable ID ordering.');
expect($list['total'] === 135 && $list['pages'] === 6 && count($db->queries) === 2, 'Expected one count and one bounded data query.');
expect(str_contains($db->queries[1], 'LIMIT 25 OFFSET 0'), 'Message retrieval must have a SQL limit.');
$second = message_list($db, ['p' => '2']);
expect($second['rows'][0]['messageId'] === 110 && count($second['rows']) === 25, 'Second page overlaps the first or has the wrong size.');
expect(!array_intersect(array_column($list['rows'], 'messageId'), array_column($second['rows'], 'messageId')), 'Pages overlap.');
$last = message_list($db, ['p' => '999999999', 'per_page' => '50']);
expect($last['p'] === 3 && count($last['rows']) === 35, 'Out-of-range pages must clamp to the final page.');
expect(count(message_list($db, ['per_page' => '100'])['rows']) === 100, 'Maximum page size was not applied.');
$ascending = message_list($db, ['order' => 'senderName:asc']);
expect($ascending['rows'][0]['messageId'] === 1, 'Search ordering was not applied in the database.');
foreach (['100%_!', '%', '_', '!', 'special@example.com', 'unique-phone', 'Message 135'] as $term) {
    $result = message_list($db, ['q' => $term]);
    expect($result['total'] === 1 && count($result['rows']) === 1, 'Search failed to match a literal term across all pages: ' . $term);
}
$empty = message_list($db, ['q' => 'no-such-message', 'p' => '3']);
expect($empty['rows'] === [] && $empty['p'] === 1 && $empty['pages'] === 1, 'Empty searches must produce an empty first page.');
$db->queries = [];
expect(message_edit_record($db, '1')['messageText'] === 'Literal 100%_! match', 'Editor did not retrieve the requested off-page message.');
expect(count($db->queries) === 1 && str_contains($db->queries[0], 'WHERE messageId = ?'), 'Editor must use one ID lookup without retrieving a list.');
foreach ([['order' => 'messageId:asc'], ['order' => 'dateSent:desc; DROP TABLE messages'], ['order' => ['dateSent:desc']], ['per_page' => '1000'], ['per_page' => ['25']], ['p' => '0'], ['p' => '-1'], ['p' => ['1']], ['q' => ['term']], ['q' => str_repeat('x', 201)]] as $query) {
    try {
        message_list($db, $query);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid list options were accepted.');
}
foreach (['0', '-1', 'invalid', '9999'] as $id) {
    try {
        message_edit_record($db, $id);
    } catch (RuntimeException $e) {
        continue;
    }
    throw new RuntimeException('Invalid or missing edit record was accepted.');
}
parse_str(substr(message_list_url($second, ['p' => 3, 'edit' => 100]), 1), $parameters);
expect($parameters['p'] === '3' && $parameters['edit'] === '100' && $parameters['page'] === 'messages' && $parameters['order'] === 'dateSent:desc', 'Navigation URLs lost list state.');
foreach ([1, 2, 6] as $page) {
    $state = message_list($db, ['p' => (string)$page, 'order' => 'senderName:desc', 'q' => 'Sender']);
    $xpath = new DOMXPath(pagination_document($state));
    expect($xpath->query('//*[@aria-disabled="true"]')->length === ($page === 2 ? 0 : 1), 'Unavailable pagination directions must remain visible and disabled.');
    foreach (['prev' => -1, 'next' => 1] as $relation => $offset) {
        $links = $xpath->query('//a[@rel="' . $relation . '"]');
        $available = $page + $offset >= 1 && $page + $offset <= 6;
        expect($links->length === ($available ? 1 : 0), 'Incorrect available pagination direction.');
        if ($available) {
            parse_str(substr($links->item(0)->getAttribute('href'), 1), $query);
            expect($query['p'] === (string)($page + $offset) && $query['q'] === 'Sender' && $query['order'] === 'senderName:desc' && $query['per_page'] === '25', 'Pagination link lost the next page or active filters.');
        }
    }
}
$emptyNavigation = new DOMXPath(pagination_document($empty));
expect($emptyNavigation->query('//*[@aria-disabled="true"]')->length === 2 && $emptyNavigation->query('//a')->length === 0, 'Empty lists must show both unavailable navigation directions.');
echo "Message pagination, search, ordering and editor checks passed.\n";
