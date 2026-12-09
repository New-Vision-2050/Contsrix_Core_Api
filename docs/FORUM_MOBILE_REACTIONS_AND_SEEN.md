# المنتدى — الرياكشن ومين شاف الرسالة

## الرياكشن

الجروب فيه `allow_reactions`. لو `false` متعملش زر الرياكشن، والطلب يرجع `403`.

الضغط يبدّل نفس الإيموجي: أول مرة يضيف، والتانية يشيل.

`POST /api/v1/forum/groups/{groupId}/messages/{messageId}/reactions`

```json
{ "emoji": "👍" }
```

المسموح: `👍` `❤️` `😂` `😮` `😢` `🙏`.

الرد هو الرسالة وفيها:

```json
"reactions": [
  { "emoji": "👍", "count": 2, "user_ids": ["uuid-1", "uuid-2"] }
]
```

`mine` تتحسب محليًا: `user_ids` فيها id المستخدم الحالي. حدث `forum.message.reacted` على `private-forum.group.{groupId}` يستبدل الرسالة كلها، ومنها `reactions`. الرياكشن لا يرسل إشعارًا ولا يغيّر عداد غير المقروء.

## مين شاف

الزر يظهر فقط لما `can_see_readers` يكون `true` على الرسالة أو الإعلان.

| مين | الرسائل | الإعلانات |
|---|---|---|
| صاحب الرسالة أو الإعلان | يشوف مين شاف رسالته | يشوف مين شاف إعلانه |
| أدمن الجروب | يشوف كل رسائل الجروب | — |
| أدمن المنتدى | يشوف كل الرسائل | يشوف كل الإعلانات |
| أي عضو تاني | مفيش زر، والطلب `403` | مفيش زر، والطلب `403` |

صاحب المحتوى نفسه مش موجود في القائمة. `seen_count` هو عدد غيرك اللي شافوا.

### رسالة

المشاهدة من فتح الشات: `POST .../groups/{groupId}/read` يحدّث `last_read_at`. أي عضو `last_read_at` بتاعه بعد وقت الرسالة يبقى شافها.

`GET /api/v1/forum/groups/{groupId}/messages/{messageId}/readers`

`can_see_readers` راجع مع كل رسالة في `GET .../messages`.

### إعلان

المشاهدة من فتح الإعلان: `POST /forums/{forumId}/announcements/read`.

`GET /api/v1/forum/forums/{forumId}/announcements/{announcementId}/readers`

`can_see_readers` راجع مع كل إعلان في `GET /forums/{forumId}/announcements`. `author.id` هو صاحب الإعلان.

### شكل الرد

```json
{
  "seen_count": 2,
  "readers": [
    { "id": "uuid", "name": "سعد عادل مشعل", "seen_at": "2026-12-09T12:00:00.000000Z" }
  ]
}
```

اعرض العدد على الرسالة، والضغط يفتح الأسماء ووقت المشاهدة. `403` لو المستخدم مش صاحب المحتوى ومش أدمن.
