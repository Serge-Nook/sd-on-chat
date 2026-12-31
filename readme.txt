=== SD-ON Chat ===
Tags: chat, messenger, private messages, group chat, community
Requires at least: 6.3
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Real-time chat for registered users: direct messages, group rooms and the global SD-ON chat, moderation, emoji, animated stickers, link previews and 10 themes.

== Description ==

* Android app (folder android/ in the repository) that opens the chat of the site in full screen.
* Corner widget on every page and the [wpsite_chat] shortcode for a full-size chat.
* Direct chats, group rooms with admins, and the SD-ON general chat that every allowed user joins automatically.
* Typing indicator, sent/read status, unread counters, history with infinite scroll.
* Edit and delete messages, B / I / U and Markdown formatting, emoji picker with search and recent emoji, animated Lottie stickers.
* Image and file attachments stored in a protected folder and served only to chat members.
* Link previews (Open Graph) with caching and a blocked domain list.
* Moderation: reports, 10 min / 60 min / permanent mutes, personal blocks, stop-words, moderation log, CSV export.
* E-mail digests for offline users, browser notifications, sound.
* 10 themes, 5 of them animated (Aurora, Neon, Matrix, Space, Fireflies); animations respect prefers-reduced-motion.
* REST API wpsitechat/v1, polling (no WebSocket server required).
* Russian, English and Chinese (Simplified).

Author: Горшков Сергей Владимирович — https://nookbat.ru/

== Installation ==

1. Upload the zip in Plugins → Add New → Upload Plugin and activate it.
2. Open SD-ON Chat → Settings. The widget appears for logged-in users right away.
3. Optional: add [wpsite_chat] to a page. Attributes: theme="dark", height="600", chat="sdon" or a chat ID.

== Frequently Asked Questions ==

= Can guests use the chat? =

No. Guests see an invitation with a login/registration button on pages with [wpsite_chat]. Text, button and URL are set in SD-ON Chat → Guest access.

= Who can moderate? =

Administrators and users with the wpsitechat_moderate capability (the "Chat moderator" role is created on activation).

== Changelog ==

= 0.4.0 =
* New: Firebase Cloud Messaging (HTTP v1) push notifications for the Android app (configured via service account JSON in Settings → Notifications).
* New: Android app update warning setting (latest version and optional warning text, without a download link).
* Android app 1.1.0: Firebase push notifications (`ru.sdonchat`), startup new-version warning dialog.

= 0.3.1 =
* Fix: only chat members can react to messages; preview images are served only to users who can read a message with that preview.
* Fix: editing a message updates its mentions.
* Fix: the Android check returns one entry per chat, so a busy chat no longer hides the others.
* Android app 1.0.3: notifications are removed after logout; a canceled shared photo is no longer sent by the next attachment; shared photos are copied in the background (up to 30 MB).

= 0.3.0 =
* New: @mentions with autocomplete from chat members, highlighting and notifications (also in the SD-ON chat).
* New: emoji reactions from the message menu; counters are shown under the message.
* New: search messages in the current chat; a result scrolls to the message, loading older history if needed.
* New: pinned message in a chat (direct chats — both users, groups — chat admins, SD-ON — moderators).
* New: link preview images are loaded through the site ("Links" tab), so other sites do not see readers' IP addresses.
* New: `wpsitechat_scan_file` filter for antivirus checks of uploads; Content-Security-Policy on the app page; polling slows down after 5 minutes without activity; user data for message lists is loaded in one query.
* New: endpoint `/?sdon_app=check` for the Android app's background notifications, and `&c=ID` to open a chat.
* Android app 1.0.2: notifications about new messages without Firebase (about every 15 minutes), sharing photos and text to a chat.
* Fix: the lightbox shows in native fullscreen; a tap on the photo no longer closes it; avatars above 40 MP are rejected; avatar files are deleted with the user.

= 0.2.0 =
* New: images open in a lightbox over the chat: zoom (wheel, pinch, double tap), drag, arrows/swipe between the chat's images, download, Esc/Back to close.
* New: large images are shown as 640 px previews in the message list; the original loads only in the lightbox. Previews of old images are created on first view.
* New: profile in chat settings — users change their nickname (WordPress display name) and upload an avatar (square, 256 px) used on the whole site, including over Gravatar and social login avatars.
* New: "Profile" settings tab — allow nickname/avatar changes, one change per N hours (default 24), maximum avatar size.
* New: moderators can reset a user's nickname or avatar from the message menu; changes and resets are recorded in the moderation log.

= 0.1.7 =
* Fix: the app page without chat access can scroll down to Log out on short screens.
* Android app 1.0.1: custom login pages and redirects stay inside the app; downloads with the same file name no longer fail.

= 0.1.6 =
* Fix: long text in a reply quote no longer runs outside the message bubble.
* New: full-screen app page /?sdon_app=1 for the SD-ON Chat Android app, with log out in the chat settings and Android back button support.

= 0.1.5 =
* The caption length is checked before a file is uploaded.

= 0.1.4 =
* Long pasted text is no longer clipped silently: the chat shows the length limit instead.

= 0.1.3 =
* The chat checks the same length limit as the server; a rejected edit keeps the text in the composer.

= 0.1.2 =
* Reply quotes update after the original is edited or deleted.
* Widget offsets are limited to the screen size; the panel fits next to the offset.
* Message length is capped at 16000 characters even when the limit is 0; failed saves return an error.

= 0.1.1 =
* Reply to messages (quote, jump to the original).
* Full screen button.
* Widget offset from the bottom and from the side.
* Theme animations follow the user setting even when the OS asks to reduce motion.
* Fixes: unlimited message length, e-mail digests for users who were online, sticker player cleanup, CSV escaping, unmute rights.

= 0.1.0 =
* First release.
