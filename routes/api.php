<?php
declare(strict_types=1);

use App\Core\Router;
use App\Middleware\AuthMiddleware;
use App\Middleware\BotAuthMiddleware;
use App\Middleware\BotValidationMiddleware;
use App\Middleware\RateLimitMiddleware;

/** @var Router $router */

// Public client auth + health routes (no auth required)
$router->group('/api', function (Router $router) {
    $router->post('/auth/register', 'App\\Controllers\\AuthController@register');
    $router->post('/auth/login', 'App\\Controllers\\AuthController@login');
    $router->get('/health', 'App\\Controllers\\HealthController@check');
}, [RateLimitMiddleware::class]);

// Telegram Bot API mirror — auto-generated from resources/telegram/bot-api-10.5.json.
// Every method is reachable as both /bot<token>/<method> (Telegram canonical) and /bot/<token>/<method>,
// via GET and POST. Method names are matched case-insensitively by the router.
$router->group('/bot', function (Router $router) {

    // BotSettingsController
    $router->match(['GET', 'POST'], '/{token}/close', 'App\\Controllers\\BotApi\\BotSettingsController@close');
    $router->match(['GET', 'POST'], '/{token}/deleteMyCommands', 'App\\Controllers\\BotApi\\BotSettingsController@deleteMyCommands');
    $router->match(['GET', 'POST'], '/{token}/getMe', 'App\\Controllers\\BotApi\\BotSettingsController@getMe');
    $router->match(['GET', 'POST'], '/{token}/getMyCommands', 'App\\Controllers\\BotApi\\BotSettingsController@getMyCommands');
    $router->match(['GET', 'POST'], '/{token}/getMyDefaultAdministratorRights', 'App\\Controllers\\BotApi\\BotSettingsController@getMyDefaultAdministratorRights');
    $router->match(['GET', 'POST'], '/{token}/getMyDescription', 'App\\Controllers\\BotApi\\BotSettingsController@getMyDescription');
    $router->match(['GET', 'POST'], '/{token}/getMyName', 'App\\Controllers\\BotApi\\BotSettingsController@getMyName');
    $router->match(['GET', 'POST'], '/{token}/getMyShortDescription', 'App\\Controllers\\BotApi\\BotSettingsController@getMyShortDescription');
    $router->match(['GET', 'POST'], '/{token}/logOut', 'App\\Controllers\\BotApi\\BotSettingsController@logOut');
    $router->match(['GET', 'POST'], '/{token}/setMyCommands', 'App\\Controllers\\BotApi\\BotSettingsController@setMyCommands');
    $router->match(['GET', 'POST'], '/{token}/setMyDefaultAdministratorRights', 'App\\Controllers\\BotApi\\BotSettingsController@setMyDefaultAdministratorRights');
    $router->match(['GET', 'POST'], '/{token}/setMyDescription', 'App\\Controllers\\BotApi\\BotSettingsController@setMyDescription');
    $router->match(['GET', 'POST'], '/{token}/setMyName', 'App\\Controllers\\BotApi\\BotSettingsController@setMyName');
    $router->match(['GET', 'POST'], '/{token}/setMySettings', 'App\\Controllers\\BotApi\\BotSettingsController@setMySettings');
    $router->match(['GET', 'POST'], '/{token}/setMyShortDescription', 'App\\Controllers\\BotApi\\BotSettingsController@setMyShortDescription');

    // BusinessController
    $router->match(['GET', 'POST'], '/{token}/deleteBusinessAccountGift', 'App\\Controllers\\BotApi\\BusinessController@deleteBusinessAccountGift');
    $router->match(['GET', 'POST'], '/{token}/deleteBusinessMessages', 'App\\Controllers\\BotApi\\BusinessController@deleteBusinessMessages');
    $router->match(['GET', 'POST'], '/{token}/getBusinessAccountGifts', 'App\\Controllers\\BotApi\\BusinessController@getBusinessAccountGifts');
    $router->match(['GET', 'POST'], '/{token}/getBusinessAccountStarBalance', 'App\\Controllers\\BotApi\\BusinessController@getBusinessAccountStarBalance');
    $router->match(['GET', 'POST'], '/{token}/getBusinessConnection', 'App\\Controllers\\BotApi\\BusinessController@getBusinessConnection');
    $router->match(['GET', 'POST'], '/{token}/readBusinessMessage', 'App\\Controllers\\BotApi\\BusinessController@readBusinessMessage');
    $router->match(['GET', 'POST'], '/{token}/removeBusinessAccountProfilePhoto', 'App\\Controllers\\BotApi\\BusinessController@removeBusinessAccountProfilePhoto');
    $router->match(['GET', 'POST'], '/{token}/setBusinessAccountBio', 'App\\Controllers\\BotApi\\BusinessController@setBusinessAccountBio');
    $router->match(['GET', 'POST'], '/{token}/setBusinessAccountGiftSettings', 'App\\Controllers\\BotApi\\BusinessController@setBusinessAccountGiftSettings');
    $router->match(['GET', 'POST'], '/{token}/setBusinessAccountName', 'App\\Controllers\\BotApi\\BusinessController@setBusinessAccountName');
    $router->match(['GET', 'POST'], '/{token}/setBusinessAccountProfilePhoto', 'App\\Controllers\\BotApi\\BusinessController@setBusinessAccountProfilePhoto');
    $router->match(['GET', 'POST'], '/{token}/setBusinessAccountUsername', 'App\\Controllers\\BotApi\\BusinessController@setBusinessAccountUsername');
    $router->match(['GET', 'POST'], '/{token}/transferBusinessAccountStars', 'App\\Controllers\\BotApi\\BusinessController@transferBusinessAccountStars');

    // CallbackController
    $router->match(['GET', 'POST'], '/{token}/answerCallbackQuery', 'App\\Controllers\\BotApi\\CallbackController@answerCallbackQuery');

    // ChatController
    $router->match(['GET', 'POST'], '/{token}/approveChatJoinRequest', 'App\\Controllers\\BotApi\\ChatController@approveChatJoinRequest');
    $router->match(['GET', 'POST'], '/{token}/banChatMember', 'App\\Controllers\\BotApi\\ChatController@banChatMember');
    $router->match(['GET', 'POST'], '/{token}/banChatSenderChat', 'App\\Controllers\\BotApi\\ChatController@banChatSenderChat');
    $router->match(['GET', 'POST'], '/{token}/createChatInviteLink', 'App\\Controllers\\BotApi\\ChatController@createChatInviteLink');
    $router->match(['GET', 'POST'], '/{token}/declineChatJoinRequest', 'App\\Controllers\\BotApi\\ChatController@declineChatJoinRequest');
    $router->match(['GET', 'POST'], '/{token}/deleteChatPhoto', 'App\\Controllers\\BotApi\\ChatController@deleteChatPhoto');
    $router->match(['GET', 'POST'], '/{token}/deleteChatStickerSet', 'App\\Controllers\\BotApi\\ChatController@deleteChatStickerSet');
    $router->match(['GET', 'POST'], '/{token}/editChatInviteLink', 'App\\Controllers\\BotApi\\ChatController@editChatInviteLink');
    $router->match(['GET', 'POST'], '/{token}/exportChatInviteLink', 'App\\Controllers\\BotApi\\ChatController@exportChatInviteLink');
    $router->match(['GET', 'POST'], '/{token}/getChat', 'App\\Controllers\\BotApi\\ChatController@getChat');
    $router->match(['GET', 'POST'], '/{token}/getChatAdministrators', 'App\\Controllers\\BotApi\\ChatController@getChatAdministrators');
    $router->match(['GET', 'POST'], '/{token}/getChatMember', 'App\\Controllers\\BotApi\\ChatController@getChatMember');
    $router->match(['GET', 'POST'], '/{token}/getChatMemberCount', 'App\\Controllers\\BotApi\\ChatController@getChatMemberCount');
    $router->match(['GET', 'POST'], '/{token}/getChatMenuButton', 'App\\Controllers\\BotApi\\ChatController@getChatMenuButton');
    $router->match(['GET', 'POST'], '/{token}/getChatShareThemeBackdrops', 'App\\Controllers\\BotApi\\ChatController@getChatShareThemeBackdrops');
    $router->match(['GET', 'POST'], '/{token}/leaveChat', 'App\\Controllers\\BotApi\\ChatController@leaveChat');
    $router->match(['GET', 'POST'], '/{token}/pinChatMessage', 'App\\Controllers\\BotApi\\ChatController@pinChatMessage');
    $router->match(['GET', 'POST'], '/{token}/promoteChatMember', 'App\\Controllers\\BotApi\\ChatController@promoteChatMember');
    $router->match(['GET', 'POST'], '/{token}/restrictChatMember', 'App\\Controllers\\BotApi\\ChatController@restrictChatMember');
    $router->match(['GET', 'POST'], '/{token}/revokeChatInviteLink', 'App\\Controllers\\BotApi\\ChatController@revokeChatInviteLink');
    $router->match(['GET', 'POST'], '/{token}/setChatAdministratorCustomTitle', 'App\\Controllers\\BotApi\\ChatController@setChatAdministratorCustomTitle');
    $router->match(['GET', 'POST'], '/{token}/setChatDescription', 'App\\Controllers\\BotApi\\ChatController@setChatDescription');
    $router->match(['GET', 'POST'], '/{token}/setChatMenuButton', 'App\\Controllers\\BotApi\\ChatController@setChatMenuButton');
    $router->match(['GET', 'POST'], '/{token}/setChatPermissions', 'App\\Controllers\\BotApi\\ChatController@setChatPermissions');
    $router->match(['GET', 'POST'], '/{token}/setChatPhoto', 'App\\Controllers\\BotApi\\ChatController@setChatPhoto');
    $router->match(['GET', 'POST'], '/{token}/setChatStickerSet', 'App\\Controllers\\BotApi\\ChatController@setChatStickerSet');
    $router->match(['GET', 'POST'], '/{token}/setChatTitle', 'App\\Controllers\\BotApi\\ChatController@setChatTitle');
    $router->match(['GET', 'POST'], '/{token}/unbanChatMember', 'App\\Controllers\\BotApi\\ChatController@unbanChatMember');
    $router->match(['GET', 'POST'], '/{token}/unbanChatSenderChat', 'App\\Controllers\\BotApi\\ChatController@unbanChatSenderChat');
    $router->match(['GET', 'POST'], '/{token}/unpinAllChatMessages', 'App\\Controllers\\BotApi\\ChatController@unpinAllChatMessages');
    $router->match(['GET', 'POST'], '/{token}/unpinChatMessage', 'App\\Controllers\\BotApi\\ChatController@unpinChatMessage');

    // ForumController
    $router->match(['GET', 'POST'], '/{token}/closeForumTopic', 'App\\Controllers\\BotApi\\ForumController@closeForumTopic');
    $router->match(['GET', 'POST'], '/{token}/closeGeneralForumTopic', 'App\\Controllers\\BotApi\\ForumController@closeGeneralForumTopic');
    $router->match(['GET', 'POST'], '/{token}/createForumTopic', 'App\\Controllers\\BotApi\\ForumController@createForumTopic');
    $router->match(['GET', 'POST'], '/{token}/deleteForumTopic', 'App\\Controllers\\BotApi\\ForumController@deleteForumTopic');
    $router->match(['GET', 'POST'], '/{token}/editForumTopic', 'App\\Controllers\\BotApi\\ForumController@editForumTopic');
    $router->match(['GET', 'POST'], '/{token}/editGeneralForumTopic', 'App\\Controllers\\BotApi\\ForumController@editGeneralForumTopic');
    $router->match(['GET', 'POST'], '/{token}/getForumTopicIconStickers', 'App\\Controllers\\BotApi\\ForumController@getForumTopicIconStickers');
    $router->match(['GET', 'POST'], '/{token}/hideGeneralForumTopic', 'App\\Controllers\\BotApi\\ForumController@hideGeneralForumTopic');
    $router->match(['GET', 'POST'], '/{token}/reopenForumTopic', 'App\\Controllers\\BotApi\\ForumController@reopenForumTopic');
    $router->match(['GET', 'POST'], '/{token}/reopenGeneralForumTopic', 'App\\Controllers\\BotApi\\ForumController@reopenGeneralForumTopic');
    $router->match(['GET', 'POST'], '/{token}/unhideGeneralForumTopic', 'App\\Controllers\\BotApi\\ForumController@unhideGeneralForumTopic');
    $router->match(['GET', 'POST'], '/{token}/unpinAllForumTopicMessages', 'App\\Controllers\\BotApi\\ForumController@unpinAllForumTopicMessages');
    $router->match(['GET', 'POST'], '/{token}/unpinAllGeneralForumTopicMessages', 'App\\Controllers\\BotApi\\ForumController@unpinAllGeneralForumTopicMessages');

    // GameController
    $router->match(['GET', 'POST'], '/{token}/getGameHighScores', 'App\\Controllers\\BotApi\\GameController@getGameHighScores');
    $router->match(['GET', 'POST'], '/{token}/sendGame', 'App\\Controllers\\BotApi\\GameController@sendGame');
    $router->match(['GET', 'POST'], '/{token}/setGameScore', 'App\\Controllers\\BotApi\\GameController@setGameScore');

    // InlineController
    $router->match(['GET', 'POST'], '/{token}/answerInlineQuery', 'App\\Controllers\\BotApi\\InlineController@answerInlineQuery');
    $router->match(['GET', 'POST'], '/{token}/answerWebAppQuery', 'App\\Controllers\\BotApi\\InlineController@answerWebAppQuery');
    $router->match(['GET', 'POST'], '/{token}/answerWidgetQuery', 'App\\Controllers\\BotApi\\InlineController@answerWidgetQuery');
    $router->match(['GET', 'POST'], '/{token}/savePreparedInlineMessage', 'App\\Controllers\\BotApi\\InlineController@savePreparedInlineMessage');
    $router->match(['GET', 'POST'], '/{token}/savePreparedKeyboardButton', 'App\\Controllers\\BotApi\\InlineController@savePreparedKeyboardButton');

    // MediaController
    $router->match(['GET', 'POST'], '/{token}/getFile', 'App\\Controllers\\BotApi\\MediaController@getFile');

    // MessageSendController
    $router->match(['GET', 'POST'], '/{token}/sendAnimation', 'App\\Controllers\\BotApi\\MessageSendController@sendAnimation');
    $router->match(['GET', 'POST'], '/{token}/sendAudio', 'App\\Controllers\\BotApi\\MessageSendController@sendAudio');
    $router->match(['GET', 'POST'], '/{token}/sendDocument', 'App\\Controllers\\BotApi\\MessageSendController@sendDocument');
    $router->match(['GET', 'POST'], '/{token}/sendLivePhoto', 'App\\Controllers\\BotApi\\MessageSendController@sendLivePhoto');
    $router->match(['GET', 'POST'], '/{token}/sendMediaGroup', 'App\\Controllers\\BotApi\\MessageSendController@sendMediaGroup');
    $router->match(['GET', 'POST'], '/{token}/sendMessage', 'App\\Controllers\\BotApi\\MessageSendController@sendMessage');
    $router->match(['GET', 'POST'], '/{token}/sendPaidMedia', 'App\\Controllers\\BotApi\\MessageSendController@sendPaidMedia');
    $router->match(['GET', 'POST'], '/{token}/sendPhoto', 'App\\Controllers\\BotApi\\MessageSendController@sendPhoto');
    $router->match(['GET', 'POST'], '/{token}/sendSticker', 'App\\Controllers\\BotApi\\MessageSendController@sendSticker');
    $router->match(['GET', 'POST'], '/{token}/sendVideo', 'App\\Controllers\\BotApi\\MessageSendController@sendVideo');
    $router->match(['GET', 'POST'], '/{token}/sendVideoNote', 'App\\Controllers\\BotApi\\MessageSendController@sendVideoNote');
    $router->match(['GET', 'POST'], '/{token}/sendVoice', 'App\\Controllers\\BotApi\\MessageSendController@sendVoice');

    // MessageContentController
    $router->match(['GET', 'POST'], '/{token}/sendChatAction', 'App\\Controllers\\BotApi\\MessageContentController@sendChatAction');
    $router->match(['GET', 'POST'], '/{token}/sendChecklist', 'App\\Controllers\\BotApi\\MessageContentController@sendChecklist');
    $router->match(['GET', 'POST'], '/{token}/sendContact', 'App\\Controllers\\BotApi\\MessageContentController@sendContact');
    $router->match(['GET', 'POST'], '/{token}/sendDice', 'App\\Controllers\\BotApi\\MessageContentController@sendDice');
    $router->match(['GET', 'POST'], '/{token}/sendLocation', 'App\\Controllers\\BotApi\\MessageContentController@sendLocation');
    $router->match(['GET', 'POST'], '/{token}/sendMessageDraft', 'App\\Controllers\\BotApi\\MessageContentController@sendMessageDraft');
    $router->match(['GET', 'POST'], '/{token}/sendPoll', 'App\\Controllers\\BotApi\\MessageContentController@sendPoll');
    $router->match(['GET', 'POST'], '/{token}/sendRichMessage', 'App\\Controllers\\BotApi\\MessageContentController@sendRichMessage');
    $router->match(['GET', 'POST'], '/{token}/sendRichMessageDraft', 'App\\Controllers\\BotApi\\MessageContentController@sendRichMessageDraft');
    $router->match(['GET', 'POST'], '/{token}/sendVenue', 'App\\Controllers\\BotApi\\MessageContentController@sendVenue');

    // MessageForwardController
    $router->match(['GET', 'POST'], '/{token}/copyMessage', 'App\\Controllers\\BotApi\\MessageForwardController@copyMessage');
    $router->match(['GET', 'POST'], '/{token}/copyMessages', 'App\\Controllers\\BotApi\\MessageForwardController@copyMessages');
    $router->match(['GET', 'POST'], '/{token}/forwardMessage', 'App\\Controllers\\BotApi\\MessageForwardController@forwardMessage');
    $router->match(['GET', 'POST'], '/{token}/forwardMessages', 'App\\Controllers\\BotApi\\MessageForwardController@forwardMessages');

    // MessageEditController
    $router->match(['GET', 'POST'], '/{token}/deleteMessage', 'App\\Controllers\\BotApi\\MessageEditController@deleteMessage');
    $router->match(['GET', 'POST'], '/{token}/deleteMessages', 'App\\Controllers\\BotApi\\MessageEditController@deleteMessages');
    $router->match(['GET', 'POST'], '/{token}/editMessageCaption', 'App\\Controllers\\BotApi\\MessageEditController@editMessageCaption');
    $router->match(['GET', 'POST'], '/{token}/editMessageChecklist', 'App\\Controllers\\BotApi\\MessageEditController@editMessageChecklist');
    $router->match(['GET', 'POST'], '/{token}/editMessageLiveLocation', 'App\\Controllers\\BotApi\\MessageEditController@editMessageLiveLocation');
    $router->match(['GET', 'POST'], '/{token}/editMessageMedia', 'App\\Controllers\\BotApi\\MessageEditController@editMessageMedia');
    $router->match(['GET', 'POST'], '/{token}/editMessageReplyMarkup', 'App\\Controllers\\BotApi\\MessageEditController@editMessageReplyMarkup');
    $router->match(['GET', 'POST'], '/{token}/editMessageText', 'App\\Controllers\\BotApi\\MessageEditController@editMessageText');
    $router->match(['GET', 'POST'], '/{token}/stopMessageLiveLocation', 'App\\Controllers\\BotApi\\MessageEditController@stopMessageLiveLocation');
    $router->match(['GET', 'POST'], '/{token}/stopPoll', 'App\\Controllers\\BotApi\\MessageEditController@stopPoll');

    // MessageReactionController
    $router->match(['GET', 'POST'], '/{token}/deleteAllMessageReactions', 'App\\Controllers\\BotApi\\MessageReactionController@deleteAllMessageReactions');
    $router->match(['GET', 'POST'], '/{token}/deleteMessageReaction', 'App\\Controllers\\BotApi\\MessageReactionController@deleteMessageReaction');
    $router->match(['GET', 'POST'], '/{token}/setMessageReaction', 'App\\Controllers\\BotApi\\MessageReactionController@setMessageReaction');

    // MessageWidgetController
    $router->match(['GET', 'POST'], '/{token}/editMessageWidgetData', 'App\\Controllers\\BotApi\\MessageWidgetController@editMessageWidgetData');
    $router->match(['GET', 'POST'], '/{token}/editSharedWidgetData', 'App\\Controllers\\BotApi\\MessageWidgetController@editSharedWidgetData');
    $router->match(['GET', 'POST'], '/{token}/sendSharedWidget', 'App\\Controllers\\BotApi\\MessageWidgetController@sendSharedWidget');
    $router->match(['GET', 'POST'], '/{token}/sendWidget', 'App\\Controllers\\BotApi\\MessageWidgetController@sendWidget');

    // EphemeralMessageController
    $router->match(['GET', 'POST'], '/{token}/deleteEphemeralMessage', 'App\\Controllers\\BotApi\\EphemeralMessageController@deleteEphemeralMessage');
    $router->match(['GET', 'POST'], '/{token}/editEphemeralMessageCaption', 'App\\Controllers\\BotApi\\EphemeralMessageController@editEphemeralMessageCaption');
    $router->match(['GET', 'POST'], '/{token}/editEphemeralMessageMedia', 'App\\Controllers\\BotApi\\EphemeralMessageController@editEphemeralMessageMedia');
    $router->match(['GET', 'POST'], '/{token}/editEphemeralMessageReplyMarkup', 'App\\Controllers\\BotApi\\EphemeralMessageController@editEphemeralMessageReplyMarkup');
    $router->match(['GET', 'POST'], '/{token}/editEphemeralMessageText', 'App\\Controllers\\BotApi\\EphemeralMessageController@editEphemeralMessageText');

    // MiscellaneousController
    $router->match(['GET', 'POST'], '/{token}/answerChatJoinRequestQuery', 'App\\Controllers\\BotApi\\MiscellaneousController@answerChatJoinRequestQuery');
    $router->match(['GET', 'POST'], '/{token}/answerGuestQuery', 'App\\Controllers\\BotApi\\MiscellaneousController@answerGuestQuery');
    $router->match(['GET', 'POST'], '/{token}/approveSuggestedPost', 'App\\Controllers\\BotApi\\MiscellaneousController@approveSuggestedPost');
    $router->match(['GET', 'POST'], '/{token}/createChatSubscriptionInviteLink', 'App\\Controllers\\BotApi\\MiscellaneousController@createChatSubscriptionInviteLink');
    $router->match(['GET', 'POST'], '/{token}/declineSuggestedPost', 'App\\Controllers\\BotApi\\MiscellaneousController@declineSuggestedPost');
    $router->match(['GET', 'POST'], '/{token}/editChatSubscriptionInviteLink', 'App\\Controllers\\BotApi\\MiscellaneousController@editChatSubscriptionInviteLink');
    $router->match(['GET', 'POST'], '/{token}/getManagedBotAccessSettings', 'App\\Controllers\\BotApi\\MiscellaneousController@getManagedBotAccessSettings');
    $router->match(['GET', 'POST'], '/{token}/getManagedBotToken', 'App\\Controllers\\BotApi\\MiscellaneousController@getManagedBotToken');
    $router->match(['GET', 'POST'], '/{token}/getUserChatBoosts', 'App\\Controllers\\BotApi\\MiscellaneousController@getUserChatBoosts');
    $router->match(['GET', 'POST'], '/{token}/getUserPersonalChatMessages', 'App\\Controllers\\BotApi\\MiscellaneousController@getUserPersonalChatMessages');
    $router->match(['GET', 'POST'], '/{token}/replaceManagedBotToken', 'App\\Controllers\\BotApi\\MiscellaneousController@replaceManagedBotToken');
    $router->match(['GET', 'POST'], '/{token}/sendChatJoinRequestWebApp', 'App\\Controllers\\BotApi\\MiscellaneousController@sendChatJoinRequestWebApp');
    $router->match(['GET', 'POST'], '/{token}/setChatMemberTag', 'App\\Controllers\\BotApi\\MiscellaneousController@setChatMemberTag');
    $router->match(['GET', 'POST'], '/{token}/setManagedBotAccessSettings', 'App\\Controllers\\BotApi\\MiscellaneousController@setManagedBotAccessSettings');

    // PassportController
    $router->match(['GET', 'POST'], '/{token}/setPassportDataErrors', 'App\\Controllers\\BotApi\\PassportController@setPassportDataErrors');

    // PaymentController
    $router->match(['GET', 'POST'], '/{token}/answerPreCheckoutQuery', 'App\\Controllers\\BotApi\\PaymentController@answerPreCheckoutQuery');
    $router->match(['GET', 'POST'], '/{token}/answerShippingQuery', 'App\\Controllers\\BotApi\\PaymentController@answerShippingQuery');
    $router->match(['GET', 'POST'], '/{token}/createInvoiceLink', 'App\\Controllers\\BotApi\\PaymentController@createInvoiceLink');
    $router->match(['GET', 'POST'], '/{token}/getStarTransactions', 'App\\Controllers\\BotApi\\PaymentController@getStarTransactions');
    $router->match(['GET', 'POST'], '/{token}/refundStarPayment', 'App\\Controllers\\BotApi\\PaymentController@refundStarPayment');
    $router->match(['GET', 'POST'], '/{token}/sendInvoice', 'App\\Controllers\\BotApi\\PaymentController@sendInvoice');

    // StarsController
    $router->match(['GET', 'POST'], '/{token}/convertGiftToStars', 'App\\Controllers\\BotApi\\StarsController@convertGiftToStars');
    $router->match(['GET', 'POST'], '/{token}/editUserStarSubscription', 'App\\Controllers\\BotApi\\StarsController@editUserStarSubscription');
    $router->match(['GET', 'POST'], '/{token}/getAvailableGifts', 'App\\Controllers\\BotApi\\StarsController@getAvailableGifts');
    $router->match(['GET', 'POST'], '/{token}/getChatGifts', 'App\\Controllers\\BotApi\\StarsController@getChatGifts');
    $router->match(['GET', 'POST'], '/{token}/getMyStarBalance', 'App\\Controllers\\BotApi\\StarsController@getMyStarBalance');
    $router->match(['GET', 'POST'], '/{token}/getUniqueGift', 'App\\Controllers\\BotApi\\StarsController@getUniqueGift');
    $router->match(['GET', 'POST'], '/{token}/getUserGifts', 'App\\Controllers\\BotApi\\StarsController@getUserGifts');
    $router->match(['GET', 'POST'], '/{token}/giftPremiumSubscription', 'App\\Controllers\\BotApi\\StarsController@giftPremiumSubscription');
    $router->match(['GET', 'POST'], '/{token}/sendGift', 'App\\Controllers\\BotApi\\StarsController@sendGift');
    $router->match(['GET', 'POST'], '/{token}/transferGift', 'App\\Controllers\\BotApi\\StarsController@transferGift');
    $router->match(['GET', 'POST'], '/{token}/upgradeGift', 'App\\Controllers\\BotApi\\StarsController@upgradeGift');

    // StickerController
    $router->match(['GET', 'POST'], '/{token}/addStickerToSet', 'App\\Controllers\\BotApi\\StickerController@addStickerToSet');
    $router->match(['GET', 'POST'], '/{token}/createNewStickerSet', 'App\\Controllers\\BotApi\\StickerController@createNewStickerSet');
    $router->match(['GET', 'POST'], '/{token}/deleteStickerFromSet', 'App\\Controllers\\BotApi\\StickerController@deleteStickerFromSet');
    $router->match(['GET', 'POST'], '/{token}/deleteStickerSet', 'App\\Controllers\\BotApi\\StickerController@deleteStickerSet');
    $router->match(['GET', 'POST'], '/{token}/getCustomEmojiStickers', 'App\\Controllers\\BotApi\\StickerController@getCustomEmojiStickers');
    $router->match(['GET', 'POST'], '/{token}/getStickerSet', 'App\\Controllers\\BotApi\\StickerController@getStickerSet');
    $router->match(['GET', 'POST'], '/{token}/replaceStickerInSet', 'App\\Controllers\\BotApi\\StickerController@replaceStickerInSet');
    $router->match(['GET', 'POST'], '/{token}/setCustomEmojiStickerSetThumbnail', 'App\\Controllers\\BotApi\\StickerController@setCustomEmojiStickerSetThumbnail');
    $router->match(['GET', 'POST'], '/{token}/setStickerEmojiList', 'App\\Controllers\\BotApi\\StickerController@setStickerEmojiList');
    $router->match(['GET', 'POST'], '/{token}/setStickerKeywords', 'App\\Controllers\\BotApi\\StickerController@setStickerKeywords');
    $router->match(['GET', 'POST'], '/{token}/setStickerMaskPosition', 'App\\Controllers\\BotApi\\StickerController@setStickerMaskPosition');
    $router->match(['GET', 'POST'], '/{token}/setStickerPositionInSet', 'App\\Controllers\\BotApi\\StickerController@setStickerPositionInSet');
    $router->match(['GET', 'POST'], '/{token}/setStickerSetThumbnail', 'App\\Controllers\\BotApi\\StickerController@setStickerSetThumbnail');
    $router->match(['GET', 'POST'], '/{token}/setStickerSetTitle', 'App\\Controllers\\BotApi\\StickerController@setStickerSetTitle');
    $router->match(['GET', 'POST'], '/{token}/uploadStickerFile', 'App\\Controllers\\BotApi\\StickerController@uploadStickerFile');

    // StoriesController
    $router->match(['GET', 'POST'], '/{token}/deleteStory', 'App\\Controllers\\BotApi\\StoriesController@deleteStory');
    $router->match(['GET', 'POST'], '/{token}/editStory', 'App\\Controllers\\BotApi\\StoriesController@editStory');
    $router->match(['GET', 'POST'], '/{token}/postStory', 'App\\Controllers\\BotApi\\StoriesController@postStory');
    $router->match(['GET', 'POST'], '/{token}/repostStory', 'App\\Controllers\\BotApi\\StoriesController@repostStory');

    // UpdateController
    $router->match(['GET', 'POST'], '/{token}/deleteWebhook', 'App\\Controllers\\BotApi\\UpdateController@deleteWebhook');
    $router->match(['GET', 'POST'], '/{token}/getUpdates', 'App\\Controllers\\BotApi\\UpdateController@getUpdates');
    $router->match(['GET', 'POST'], '/{token}/getWebhookInfo', 'App\\Controllers\\BotApi\\UpdateController@getWebhookInfo');
    $router->match(['GET', 'POST'], '/{token}/setWebhook', 'App\\Controllers\\BotApi\\UpdateController@setWebhook');

    // UserController
    $router->match(['GET', 'POST'], '/{token}/getUserProfileAudios', 'App\\Controllers\\BotApi\\UserController@getUserProfileAudios');
    $router->match(['GET', 'POST'], '/{token}/getUserProfilePhotos', 'App\\Controllers\\BotApi\\UserController@getUserProfilePhotos');
    $router->match(['GET', 'POST'], '/{token}/removeChatVerification', 'App\\Controllers\\BotApi\\UserController@removeChatVerification');
    $router->match(['GET', 'POST'], '/{token}/removeMyProfilePhoto', 'App\\Controllers\\BotApi\\UserController@removeMyProfilePhoto');
    $router->match(['GET', 'POST'], '/{token}/removeUserVerification', 'App\\Controllers\\BotApi\\UserController@removeUserVerification');
    $router->match(['GET', 'POST'], '/{token}/setMyProfilePhoto', 'App\\Controllers\\BotApi\\UserController@setMyProfilePhoto');
    $router->match(['GET', 'POST'], '/{token}/setUserEmojiStatus', 'App\\Controllers\\BotApi\\UserController@setUserEmojiStatus');
    $router->match(['GET', 'POST'], '/{token}/verifyChat', 'App\\Controllers\\BotApi\\UserController@verifyChat');
    $router->match(['GET', 'POST'], '/{token}/verifyUser', 'App\\Controllers\\BotApi\\UserController@verifyUser');
}, [BotAuthMiddleware::class, RateLimitMiddleware::class, BotValidationMiddleware::class]);
