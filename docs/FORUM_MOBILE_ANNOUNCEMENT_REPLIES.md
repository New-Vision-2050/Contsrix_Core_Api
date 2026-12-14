# المنتدى — ردود ورياكشن الإعلانات

ملف الموبايل للردود والرياكشن على إعلانات المنتدى. المسارات تحت `api/v1/forum`.

الهيدر: `Authorization: Bearer {jwt}` و `X-Domain: {domain}`.

أي شخص يقدر يفتح المنتدى يقدر يرد ويعمل رياكشن على الإعلان **المنشور**. الإعلان المتجدول أو الملغي يرجع `403` برسالة «الرد والرياكشن متاحان على الإعلان المنشور فقط».

## كارت الإعلان

قائمة الإعلانات `GET /forums/{forumId}/announcements` بقت ترجع على كل إعلان:

```json
{
  "id": "uuid-الإعلان",
  "replies_count": 2,
  "reactions": [
    { "emoji": "👍", "count": 1, "user_ids": ["users.id"] }
  ]
}
```

رياكشن المستخدم الحالي لو `user_ids` فيها الـ id بتاعه. اعرض الرياكشن على نفس كارت الإعلان، وعدد الردود تحته.

## رياكشن

`POST /forums/{forumId}/announcements/{announcementId}/reactions`

```json
{ "emoji": "👍" }
```

المسموح: `👍` `❤️` `😂` `😮` `😢` `🙏`. نفس الإيموجي تاني يشيله.

الرد هو كارت الإعلان وفيه `reactions` و `replies_count` بعد التغيير.

الرياكشن لا يرسل إشعار، ولا يزود عداد الإعلانات غير المقروءة.

## الردود

`GET /forums/{forumId}/announcements/{announcementId}/replies`

```json
[
  {
    "id": "uuid",
    "announcement_id": "uuid-الإعلان",
    "body": "تمام",
    "author": { "id": "users.id", "name": "سعد عادل مشعل", "avatar_url": null },
    "created_at": "2026-12-14T09:00:00.000000Z"
  }
]
```

`author.id` هو `users.id`. `avatar_url` صورة حساب كونستريكس، ولو `null` اعرض أول حرف من الاسم.

`POST /forums/{forumId}/announcements/{announcementId}/replies`

```json
{ "body": "تمام" }
```

`body` مطلوب، وحدّه ٢٠٠٠ حرف. الرد في الاستجابة هو الرد الجديد بنفس شكل عنصر القائمة.

الرد الجديد يرسل إشعارًا **لصاحب الإعلان فقط**، مش لكل أعضاء المنتدى.

| الحقل | القيمة |
|---|---|
| `type` | `forum_announcement_reply` |
| `forum_id` | منتدى الإعلان |
| `announcement_id` | الإعلان |
| `reply_id` | الرد |

لو صاحب الإعلان هو اللي كتب الرد، مفيش إشعار. الرد لا يعلّم الإعلان كأنه غير مقروء، ولا يزود بادج الإعلانات.

`DELETE /forums/{forumId}/announcements/{announcementId}/replies/{replyId}`

الحذف لصاحب الرد أو أدمن المنتدى. غيرهم `403`.

## الوقت الحقيقي

القناة `private-forum.announcements.{forumId}`.

الحدث `forum.announcement.updated` يوصل بعد رياكشن أو رد أو حذف رد. الحمولة:

```json
{
  "forum_id": "uuid",
  "announcement": { "id": "uuid", "reactions": [], "replies_count": 3 }
}
```

استبدل كارت نفس `announcement.id` بالقيم الجديدة، وبالذات `reactions` و `replies_count`. لا تعرض إشعارًا على هذا الحدث، ولا تزود العداد.

لو شاشة الردود مفتوحة، اعمل `GET` للردود مرة ثانية بعد الحدث عشان القائمة تبقى كاملة.
