<?php
require_once __DIR__ . '/simplepie/autoloader.php';
require_once __DIR__ . '/one_config.php';

$dbFile = __DIR__ . '/one.sqlite';
$db = new PDO('sqlite:' . $dbFile);
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->exec("
    CREATE TABLE IF NOT EXISTS sent_posts (
        id TEXT PRIMARY KEY,
        pubDate TEXT
    )
");
$db->exec("
    DELETE FROM sent_posts 
    WHERE id NOT IN (
        SELECT id FROM sent_posts 
        ORDER BY rowid DESC 
        LIMIT 1000
    )
");

function convertToIST(?string $pubDate): ?string {
    if (!$pubDate) return null;
    
    try {
        $date = new DateTime($pubDate);
        $date->setTimezone(new DateTimeZone('Asia/Kolkata'));
        return $date->format('d-m-Y h:i A');
    } catch (Exception $e) {
        return $pubDate;
    }
}

function prepareHTML(string $string): string {
    $string = html_entity_decode($string);
    $string = preg_replace('/\<br(\s*)?\/?\>/i', "\n\n", $string);
    $string = preg_replace('/\<\/p\>\s*\<p\>/i', "\n\n", $string);
    $string = strip_tags($string, ['a']);
    $string = preg_replace('/\n{3,}/', "\n\n", $string);
    return $string;
}

function renderTemplate(array $data): string {
    $template = "<b>{{title}}</b>\n\n";
    if (!empty($data['date'])) {
        $template .= "Published: {{date}}\n\n";
    }
    $template .= "Read more: <a href='{{link}}'>website</a>";

    $result = $template;
    foreach ($data as $key => $value) {
        $result = str_replace("{{" . $key . "}}", $value, $result);
    }
    return $result;
}

$sentPosts = $db->query("SELECT id FROM sent_posts")->fetchAll(PDO::FETCH_COLUMN, 0);
$sentPostsMap = array_flip($sentPosts);

$insertStmt = $db->prepare("INSERT INTO sent_posts (id, pubDate) VALUES (:id, :pubDate)");

foreach ($sources as $source) {
    $feed = new SimplePie();
    $feed->set_feed_url($source);
    $feed->set_useragent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/118.0.0.0 Safari/537.36');
    $feed->enable_cache(false);
    $feed->init();
    $feed->handle_content_type();

    $items = $feed->get_items();
    $items = array_reverse($items);

    foreach ($items as $item) {
        $id = md5($item->get_id() ?: $item->get_link());

        if (isset($sentPostsMap[$id])) {
            continue;
        }

        $post = [
            'link' => $item->get_link(),
            'title' => prepareHTML($item->get_title()),
            'date' => convertToIST($item->get_date('Y-m-d H:i:s')),
            'id' => $id,
        ];

        $message = renderTemplate($post);
        $query = [
            'chat_id' => $tgChatId,
            'disable_notification' => true,
            'disable_web_page_preview' => false,
            'parse_mode' => 'HTML',
            'text' => $message,
        ];
        $url = 'https://api.telegram.org/bot' . $tgToken . '/sendMessage?' . http_build_query($query);
        file_get_contents($url);

        $insertStmt->execute([
            ':id' => $post['id'],
            ':pubDate' => $post['date']
        ]);

        $sentPostsMap[$id] = true;

        sleep(2);
    }
}