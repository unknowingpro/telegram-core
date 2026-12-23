<?php
declare(strict_types=1);

/**
 * Idempotent seed for local development / live testing.
 *   php setup/seed.php
 *
 * Creates: admin + alice + bob users, two bots (test_bot, second_bot),
 * chats (private, forum supergroup, group, channel), a gift catalog, one unique
 * gift and two share-theme backdrops. Safe to run repeatedly.
 */

if (PHP_SAPI !== 'cli') {
    exit("CLI only\n");
}

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/vendor/autoload.php';
require BASE_PATH . '/config/env.php';

use App\Core\Database;
use App\Models\ChatModel;

$db = Database::getInstance(require BASE_PATH . '/config/database.php');

$users = [
    [
        'id' => 100001, 'username' => 'admin', 'phone' => '+10000000001',
        'first_name' => 'Admin', 'last_name' => 'User', 'password' => 'Admin@12345',
        'is_bot' => 0, 'language_code' => 'en', 'bio' => 'Server administrator',
    ],
    [
        'id' => 100002, 'username' => 'alice', 'phone' => '+10000000002',
        'first_name' => 'Alice', 'last_name' => 'Ahmadi', 'password' => 'User@12345',
        'is_bot' => 0, 'language_code' => 'fa', 'bio' => 'Test user Alice',
    ],
    [
        'id' => 100003, 'username' => 'bob', 'phone' => '+10000000003',
        'first_name' => 'Bob', 'last_name' => 'Rezaei', 'password' => 'User@12345',
        'is_bot' => 0, 'language_code' => 'en', 'bio' => 'Test user Bob',
    ],
    [
        'id' => 200001, 'username' => 'test_bot', 'phone' => null,
        'first_name' => 'Test Bot', 'last_name' => null, 'password' => null,
        'is_bot' => 1, 'language_code' => 'en', 'bio' => null,
    ],
    [
        'id' => 200002, 'username' => 'second_bot', 'phone' => null,
        'first_name' => 'Second Bot', 'last_name' => null, 'password' => null,
        'is_bot' => 1, 'language_code' => 'en', 'bio' => null,
    ],
];

$now = now();
foreach ($users as $u) {
    $row = [
        'id' => $u['id'],
        'username' => $u['username'],
        'phone' => $u['phone'],
        'first_name' => $u['first_name'],
        'last_name' => $u['last_name'],
        'password_hash' => $u['password'] ? password_hash($u['password'], PASSWORD_BCRYPT) : null,
        'is_bot' => $u['is_bot'],
        'language_code' => $u['language_code'],
        'bio' => $u['bio'],
        'star_balance' => 1000,
        'updated_at' => $now,
    ];
    if ($u['is_bot']) {
        $row['can_join_groups'] = 1;
        $row['can_read_all_group_messages'] = 1;
        $row['supports_inline_queries'] = 1;
        $row['can_connect_to_business'] = 1;
        $row['has_main_web_app'] = 0;
    }
    $db->table('users')->upsert($row);
}

$fullAdminRights = [
    'is_anonymous' => false,
    'can_manage_chat' => true,
    'can_delete_messages' => true,
    'can_manage_video_chats' => true,
    'can_restrict_members' => true,
    'can_promote_members' => true,
    'can_change_info' => true,
    'can_invite_users' => true,
    'can_post_stories' => true,
    'can_edit_stories' => true,
    'can_delete_stories' => true,
    'can_post_messages' => true,
    'can_edit_messages' => true,
    'can_pin_messages' => true,
    'can_manage_topics' => true,
    'can_manage_direct_messages' => true,
    'can_manage_tags' => true,
    'can_send_welcome_messages' => true,
];

$bots = [
    [
        'user_id' => 200001,
        'token' => '200001:AAH_test_token_alpha_0123456789abcdef',
        'name' => 'Test Bot',
        'username' => 'test_bot',
        'description' => 'Primary test bot for the private Telegram server.',
        'short_description' => 'Primary test bot',
        'about' => 'Primary test bot for local development.',
        'supports_guest_queries' => 1,
        'can_manage_bots' => 1,
        'supports_join_request_queries' => 1,
        'has_topics_enabled' => 0,
        'allows_users_to_create_topics' => 1,
        'has_topic_sidebar' => 1,
        'inline_query_placeholder' => 'Search…',
        'star_balance' => 1000000,
        'default_admin_rights' => json_encode($fullAdminRights, JSON_UNESCAPED_UNICODE),
        'default_admin_rights_channels' => json_encode($fullAdminRights, JSON_UNESCAPED_UNICODE),
        'can_read_all_group_messages' => 1,
        'supports_inline_queries' => 1,
        'can_connect_to_business' => 1,
    ],
    [
        'user_id' => 200002,
        'token' => '200002:AAH_test_token_beta_0123456789abcdef',
        'name' => 'Second Bot',
        'username' => 'second_bot',
        'description' => 'Second bot used to verify tenant isolation.',
        'short_description' => 'Second test bot',
        'about' => 'Second test bot.',
        'star_balance' => 1000000,
        'default_admin_rights' => json_encode($fullAdminRights, JSON_UNESCAPED_UNICODE),
        'default_admin_rights_channels' => json_encode($fullAdminRights, JSON_UNESCAPED_UNICODE),
        'can_read_all_group_messages' => 1,
        'supports_inline_queries' => 0,
        'can_connect_to_business' => 1,
    ],
];
foreach ($bots as $b) {
    $db->table('bot_accounts')->upsert($b);
}

$giftTypes = json_encode([
    'unlimited_gifts' => true,
    'limited_gifts' => true,
    'unique_gifts' => true,
    'premium_subscription' => true,
    'gifts_from_channels' => true,
], JSON_UNESCAPED_UNICODE);

$chats = [
    [
        'id' => 100002, 'type' => 'private', 'title' => null, 'username' => 'alice',
        'first_name' => 'Alice', 'last_name' => 'Ahmadi', 'description' => null,
        'is_forum' => 0, 'member_count' => 2, 'owner_id' => 100002,
        'accepted_gift_types' => $giftTypes, 'next_message_id' => 1,
    ],
    [
        'id' => 100003, 'type' => 'private', 'title' => null, 'username' => 'bob',
        'first_name' => 'Bob', 'last_name' => 'Rezaei', 'description' => null,
        'is_forum' => 0, 'member_count' => 2, 'owner_id' => 100003,
        'accepted_gift_types' => $giftTypes, 'next_message_id' => 1,
    ],
    [
        'id' => -1000000000001, 'type' => 'supergroup', 'title' => 'Test Forum',
        'username' => 'test_forum', 'first_name' => null, 'last_name' => null,
        'description' => 'Forum supergroup for tests',
        'is_forum' => 1, 'member_count' => 4, 'owner_id' => 100001,
        'accepted_gift_types' => $giftTypes, 'next_message_id' => 10,
    ],
    [
        'id' => -1000000000002, 'type' => 'supergroup', 'title' => 'Test Group',
        'username' => 'test_group', 'first_name' => null, 'last_name' => null,
        'description' => 'Supergroup for tests', 'is_forum' => 0,
        'member_count' => 3, 'owner_id' => 100002,
        'accepted_gift_types' => $giftTypes, 'next_message_id' => 1,
    ],
    [
        'id' => -1000000000003, 'type' => 'channel', 'title' => 'Test Channel',
        'username' => 'test_channel', 'first_name' => null, 'last_name' => null,
        'description' => 'Channel for tests', 'is_forum' => 0,
        'member_count' => 2, 'owner_id' => 100001,
        'accepted_gift_types' => $giftTypes, 'next_message_id' => 1,
    ],
];
foreach ($chats as $c) {
    $db->table('chats')->upsert($c);
    $db->table('chat_permissions')->upsert([
        'chat_id' => $c['id'],
        'can_send_messages' => 1, 'can_send_audios' => 1, 'can_send_documents' => 1,
        'can_send_photos' => 1, 'can_send_videos' => 1, 'can_send_video_notes' => 1,
        'can_send_voice_notes' => 1, 'can_send_polls' => 1, 'can_send_other_messages' => 1,
        'can_add_web_page_previews' => 1, 'can_react_to_messages' => 1, 'can_edit_tag' => 1,
        'can_change_info' => 1, 'can_invite_users' => 1, 'can_pin_messages' => 1, 'can_manage_topics' => 1,
    ]);
}

$members = [
    // private chat alice <-> test_bot (chat id = alice user id)
    [100002, 100002, 'member', 0, 0],
    [100002, 200001, 'member', 0, 0],
    // private chat alice <-> bob (chat id = bob user id)
    [100003, 100002, 'member', 0, 0],
    [100003, 100003, 'member', 0, 0],
    // forum
    [-1000000000001, 100001, 'creator', 0, 1],
    [-1000000000001, 200001, 'administrator', 1, 1],
    [-1000000000001, 100002, 'member', 0, 0],
    [-1000000000001, 100003, 'member', 0, 0],
    // supergroup (non-forum)
    [-1000000000002, 100002, 'creator', 0, 1],
    [-1000000000002, 200001, 'member', 0, 0],
    [-1000000000002, 100003, 'member', 0, 0],
    // channel
    [-1000000000003, 100001, 'creator', 0, 1],
    [-1000000000003, 200001, 'administrator', 1, 1],
];
foreach ($members as [$chatId, $userId, $status, $isAdmin, $anonymous]) {
    $row = [
        'chat_id' => $chatId,
        'user_id' => $userId,
        'status' => $status,
        'role' => $status === 'creator' ? 'owner' : ($status === 'administrator' ? 'admin' : 'member'),
        'is_anonymous' => $isAdmin && $anonymous ? 1 : 0,
        'is_member' => in_array($status, ['creator', 'administrator', 'member', 'restricted'], true) ? 1 : 0,
        'permissions' => $status === 'administrator' ? json_encode($fullAdminRights, JSON_UNESCAPED_UNICODE) : null,
        'updated_at' => $now,
    ];
    $db->table('chat_members')->upsert($row);
}

// General topic for the forum
$db->table('forum_topics')->upsert([
    'chat_id' => -1000000000001,
    'message_thread_id' => 1,
    'name' => 'General',
    'icon_color' => 7322096,
    'is_hidden' => 0,
    'is_closed' => 0,
    'is_general' => 1,
]);

// Gift catalog
$sticker = [
    'file_id' => 'gift_sticker_test_1',
    'file_unique_id' => 'gift_sticker_unique_1',
    'type' => 'regular',
    'width' => 512,
    'height' => 512,
    'is_animated' => false,
    'is_video' => false,
    'emoji' => '⭐',
];
$db->table('gifts')->upsert([
    'gift_id' => 'test-gift-1',
    'sticker' => json_encode($sticker, JSON_UNESCAPED_UNICODE),
    'star_count' => 50,
    'upgrade_star_count' => 100,
    'is_premium' => 0,
    'has_colors' => 0,
    'total_count' => 1000,
    'remaining_count' => 900,
    'personal_total_count' => 10,
    'personal_remaining_count' => 10,
    'unique_gift_variant_count' => 0,
    'published_date' => time() - 86400,
]);
$db->table('gifts')->upsert([
    'gift_id' => 'test-gift-2',
    'sticker' => json_encode(array_merge($sticker, ['file_id' => 'gift_sticker_test_2', 'file_unique_id' => 'gift_sticker_unique_2', 'emoji' => '🎁']), JSON_UNESCAPED_UNICODE),
    'star_count' => 100,
    'upgrade_star_count' => 150,
    'is_premium' => 1,
    'has_colors' => 1,
    'total_count' => 500,
    'remaining_count' => 450,
    'personal_total_count' => 5,
    'personal_remaining_count' => 5,
    'unique_gift_variant_count' => 0,
    'published_date' => time() - 3600,
]);

$model = ['name' => 'Test Model', 'sticker' => $sticker];
$symbol = ['name' => 'Test Symbol', 'sticker' => $sticker];
$backdrop = ['id' => 'test-backdrop', 'name' => 'Test Backdrop', 'colors' => ['#000000', '#ffffff']];
$db->table('unique_gifts')->upsert([
    'gift_id' => 'test-gift-1',
    'base_name' => 'Golden Star',
    'name' => 'Golden Star #1',
    'number' => 1,
    'model' => json_encode($model, JSON_UNESCAPED_UNICODE),
    'symbol' => json_encode($symbol, JSON_UNESCAPED_UNICODE),
    'backdrop' => json_encode($backdrop, JSON_UNESCAPED_UNICODE),
    'is_premium' => 0,
    'is_burned' => 0,
    'is_from_blockchain' => 0,
    'colors' => json_encode(['#ffd700', '#ffffff'], JSON_UNESCAPED_UNICODE),
]);

// Share-theme backdrops
$db->table('chat_share_theme_backdrops')->upsert([
    'id' => 1,
    'name' => 'Default',
    'backdrop' => json_encode(['id' => 'default', 'name' => 'Default', 'type' => 'solid', 'color' => '#5288c1'], JSON_UNESCAPED_UNICODE),
    'sort' => 1,
]);
$db->table('chat_share_theme_backdrops')->upsert([
    'id' => 2,
    'name' => 'Sunset',
    'backdrop' => json_encode(['id' => 'sunset', 'name' => 'Sunset', 'type' => 'gradient', 'colors' => ['#ff7e5f', '#feb47b']], JSON_UNESCAPED_UNICODE),
    'sort' => 2,
]);

// A business connection for test_bot connected to alice's account
$db->table('business_accounts')->upsert([
    'business_connection_id' => 'bc_test_1',
    'user_id' => 100002,
    'bot_id' => 200001,
    'name' => 'Alice Business',
    'first_name' => 'Alice',
    'last_name' => 'Ahmadi',
    'username' => 'alice_business',
    'bio' => 'Business account for tests',
    'gift_settings' => json_encode(['show_gift_button' => true, 'accepted_gift_types' => json_decode($giftTypes, true)], JSON_UNESCAPED_UNICODE),
    'rights' => json_encode(['can_reply' => true, 'can_read_messages' => true, 'can_delete_sent_messages' => true, 'can_delete_all_messages' => true, 'can_edit_name' => true, 'can_edit_bio' => true, 'can_edit_profile_photo' => true, 'can_edit_username' => true], JSON_UNESCAPED_UNICODE),
    'can_reply' => 1,
    'is_enabled' => 1,
    'star_balance' => 5000,
]);

echo "Seed complete.\n";
echo "Users:\n";
echo "  admin  / phone +10000000001 / password Admin@12345 (user id 100001)\n";
echo "  alice  / phone +10000000002 / password User@12345  (user id 100002)\n";
echo "  bob    / phone +10000000003 / password User@12345  (user id 100003)\n";
echo "Bots:\n";
echo "  test_bot   token: 200001:AAH_test_token_alpha_0123456789abcdef\n";
echo "  second_bot token: 200002:AAH_test_token_beta_0123456789abcdef\n";
echo "Chats: 100002 (private alice<->test_bot), 100003 (private alice<->bob), -1000000000001 (Test Forum), -1000000000002 (Test Group), -1000000000003 (Test Channel)\n";
