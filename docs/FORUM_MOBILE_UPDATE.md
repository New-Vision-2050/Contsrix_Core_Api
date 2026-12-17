# المنتدى — تحديث الموبايل

ملف واحد للتغييرات الجديدة. المسارات تحت `POST/GET /api/v1/forum`.

الهيدر: `Authorization: Bearer {jwt}` و `X-Domain: {domain}`.

## 1. صورة المجموعة وصورة المرسل

صورة المجموعة: `icon_url` على كائن الجروب. لو `null` اعرض الحرف الأول من الاسم.

تغيير الصورة لصاحب صلاحية تعديل الجروب. `POST /groups/{groupId}` كـ `multipart`، والحقل `icon` صورة حتى 5MB. نفس الحقول القديمة (`name` وغيرها) تتبعت مع الصورة. الرد فيه `icon_url` الجديد. اعرضه في رأس الشات وفي قائمة المجموعات.

صورة اللي كاتب الرسالة: `sender.avatar_url`. دي صورة حسابه في كونستريكس. لو `null` اعرض الحرف الأول من `sender.name`.

في الشات، زي واتساب: صورة المرسل دايرة جنب اسمه على رسائل الآخرين. رسائلك أنت من غير صورة. الاسم يظهر لما `show_name_in_chat` يكون `true`.

```json
"sender": { "id": "uuid", "name": "سعد عادل مشعل", "avatar_url": "https://...|null" }
```

نفس `avatar_url` على أي شخص راجع من المنتدى (`author` في الإعلان، وأعضاء المجموعة).

## 2. رفع أكتر من ملف ولصق من الحافظة

`POST /groups/{groupId}/messages` كـ `multipart`.

| النوع | الملفات |
|---|---|
| `image` | `attachments[]` من 1 إلى 10 صور، كل صورة 10MB |
| `file` | `attachments[]` من 1 إلى 10 ملفات، كل ملف 20MB |
| `voice` | ملف واحد في `attachment`، مش دفعة |

لو الدفعة كلها صور: `type=image`. لو فيها ملف مش صورة: `type=file`. ملف واحد قديم لسه يتقبل في `attachment`.

لصق صورة أو ملف في خانة الكتابة يبعتهـم بنفس `attachments[]`، من غير فتح ملفات الجهاز. لو الحافظة نص بس، حطه في الخانة ومتبعتوش. لو الملف من غير اسم سمه `paste-image.png`. لو النوع مقفول في الجروب متعملش الإرسال.

الرد رسالة واحدة و`attachments` مصفوفة. اعرض كل عنصر جوه نفس الفقاعة.

## 3. رياكشن

`allow_reactions` على الجروب. لو `false` متعملش الزر.

`POST /groups/{groupId}/messages/{messageId}/reactions`

```json
{ "emoji": "👍" }
```

المسموح: `👍` `❤️` `😂` `😮` `😢` `🙏`. نفس الإيموجي تاني يشيله.

```json
"reactions": [
  { "emoji": "👍", "count": 2, "user_ids": ["uuid-1", "uuid-2"] }
]
```

رياكشنك لو `user_ids` فيها id بتاعك.

الحدث `forum.message.reacted` على `private-forum.group.{groupId}` يستبدل الرسالة وفيها `reactions`. متستخدمهوش كإشعار، ومتزودش عداد غير المقروء. الرياكشن مفيهوش push ومفيهوش `forum.group.activity`.

## 4. فوروارد

`allow_forward` على الجروب. لو `true` أي موظف فاتح الشات يقدر يحوّل، مش الأدمن بس. لو `false` متظهرش الزر.

`POST /groups/{groupId}/messages/{messageId}/forward`

```json
{ "target_group_id": "uuid" }
```

الهدف مجموعة يقدر يرسل فيها (`access.can_send`). الرسالة الجديدة باسمه:

```json
"forwarded_from": { "name": "سعد عادل مشعل", "group": "مهندسو المواقع" }
```

سطر «رسالة محوّلة» فوق النص. المرفقات تتنسخ.

## 5. مين شاف

الزر فقط لو `can_see_readers` = `true`.

- صاحب الرسالة أو الإعلان يشوف بتاعه.
- أدمن الجروب يشوف كل رسائل الجروب.
- أدمن المنتدى يشوف كل الرسائل والإعلانات.
- غيرهم `403`.

صاحب المحتوى مش في القائمة.

```
GET /groups/{groupId}/messages/{messageId}/readers
GET /forums/{forumId}/announcements/{announcementId}/readers
```

```json
{
  "seen_count": 2,
  "readers": [
    { "id": "uuid", "name": "سعد عادل مشعل", "seen_at": "2026-12-09T12:00:00.000000Z" }
  ]
}
```

الرسالة تتسجل لما يفتح الشات (`POST .../groups/{id}/read`). الإعلان لما يتفتح (`POST /forums/{forumId}/announcements/read`).

## 6. إيميل من رسائل الجروب

`POST /groups/{groupId}/messages/email`

```json
{
  "subject": "العنوان كما كتبه",
  "body": "النص كما كتبه",
  "message_ids": ["id-الرسالة"],
  "mentions": ["users.id"]
}
```

`message_ids` من `id` الرسالة في `GET .../messages`. الضغط على الدايرة أو الفقاعة يبدّل هذا الـ id في قائمة محلية. العداد = طول القائمة. لو صفر متعملش الطلب. متستخدمش Radio.

`mentions` من `GET /groups/{groupId}/mentions` والحقل `id` هو `users.id`. `@الاسم` يتحفظ معاه الـ id، ويتبعت بس لو الاسم لسه في خانة النسخة.

**To** = أصحاب الرسائل المتعلّمة، كل شخص مرة. **CC** = المنشن اللي مش في To. العنوان هو `subject` حرفياً.

## 7. إيميل من الإعلانات

فقط صاحب الإعلان (`author.id`) يبعت. غيره `403`. التحديد زي الرسائل، والبطاقة اللي مش بتاعته من غير دايرة. `announcement_ids` من `id` الإعلان.

`POST /forums/{forumId}/announcements/email`

```json
{
  "subject": "تعميم الدوام",
  "body": "نسخة من الإعلان.",
  "announcement_ids": ["uuid-إعلانك"],
  "to": ["users.id"],
  "to_all": false,
  "mentions": ["users.id"]
}
```

خانة **إلى** منشن زي النسخة، من `GET /forums/{forumId}/mentions` (`id` = `users.id`). وفي القائمة `@all`.

| إلى | الطلب |
|---|---|
| `@اسم` | `to` = ids اللي اسمهم لسه في الخانة |
| `@all` | `to_all: true` و `to` فاضي. كل أعضاء وأدمنز المنتدى غير المرسل |

لو To اتحدد، دول المستلمون. صاحب الإعلان مش بيتضاف لوحده. **CC** = `mentions` اللي مش في To. من غير To الطلب `422`.

## 8. مهمة من الرسائل

نفس تحديد الإيميل. من غير رسائل متعملش الطلب.

`POST /groups/{groupId}/tasks`

```json
{
  "title": "ابعت ملف الموقع",
  "body": "من رسائل الشات",
  "assignee_id": "users.id",
  "message_ids": ["id-الرسالة"],
  "due_at": "2026-12-10T09:00:00.000Z"
}
```

`assignee_id` من منشن المجموعة، ولازم يكون عضو. `due_at` اختياري. المسؤول يوصله إشعار `type=forum_task`. لو هو اللي أنشأ المهمة لنفسه مفيش إشعار.

`GET /groups/{groupId}/tasks` آخر ٥٠ مهمة. `POST /groups/{groupId}/tasks/{taskId}/complete` يقفلها. اللي يقفل: المسؤول أو اللي أنشأها.

```json
{
  "id": "uuid",
  "title": "ابعت ملف الموقع",
  "body": "من رسائل الشات",
  "message_ids": ["uuid"],
  "due_at": "2026-12-10T09:00:00.000000Z",
  "status": "open",
  "assignee": { "id": "uuid", "name": "سعد", "avatar_url": null },
  "author": { "id": "uuid", "name": "عمرو", "avatar_url": null }
}
```

`status` يبقى `done` بعد الإكمال، ومعاه `completed_at`.

## 9. إقرار الإعلان

وقت النشر:

```json
{
  "title": "تعميم",
  "body": "النص",
  "requires_ack": true,
  "ack_all": true,
  "ack_user_ids": []
}
```

`ack_all: true` أو `ack_user_ids` فاضي: كل جمهور المنتدى غير صاحب الإعلان. لو `ack_user_ids` فيها ناس، دول بس المطلوب منهم الإقرار، وصاحب الإعلان مش بيتضاف.

على الإعلان:

```json
"requires_ack": true,
"ack_count": 1,
"ack_total": 4,
"acknowledged": false,
"ack_user_ids": ["uuid"]
```

الزر «تم الاطلاع» يظهر لو `requires_ack` و `acknowledged` = false و id المستخدم جوه `ack_user_ids`.

`POST /forums/{forumId}/announcements/{id}/ack`

صاحب الإعلان وأدمن المنتدى:

`GET /forums/{forumId}/announcements/{id}/acks`

```json
{
  "ack_count": 1,
  "ack_total": 4,
  "acked": [{ "id": "uuid", "name": "سعد", "acknowledged_at": "2026-12-09T12:00:00.000000Z" }],
  "pending": [{ "id": "uuid", "name": "عمرو" }]
}
```

## 10. تذكير

`POST /groups/{groupId}/messages/{messageId}/reminder`

```json
{ "user_id": "users.id", "remind_at": "2026-12-10T09:00:00.000Z" }
```

`user_id` عضو في المجموعة، و`remind_at` في المستقبل. في المعاد يوصل إشعار `type=forum_reminder` وفيه نص الرسالة.

`DELETE /groups/{groupId}/reminders/{reminderId}` قبل ما يتبعت. اللي يلغي هو اللي أنشأه.

## 11. تثبيت

أدمن الجروب أو أدمن المنتدى بس. الحد `max_pins` على الجروب، والافتراضي ٣.

`POST /groups/{groupId}/messages/{messageId}/pin`

`DELETE /groups/{groupId}/messages/{messageId}/pin`

الرسالة فيها `pinned_at`. قائمة الرسائل ترجع كمان `pins` فوق، حتى لو الرسالة قديمة ومش في الصفحة الحالية. اعرضها فوق الشات، والضغط ينقل للرسالة. لو الحد خلص الرد `422`.

## 12. تصويت

`allow_polls` على الجروب. لو `false` متعملش الزر والرد `403`.

`POST /groups/{groupId}/messages` والـ `type=poll`. `body` هو السؤال. `options` من ٢ إلى ٦.

```json
{ "type": "poll", "body": "موعد الاجتماع؟", "options": ["٩", "١٠"] }
```

على الرسالة:

```json
"poll": {
  "closed": false,
  "total": 1,
  "options": [
    { "id": "uuid", "label": "٩", "votes": 1, "user_ids": ["users.id"] }
  ]
}
```

صوتك لو `user_ids` فيها id بتاعك. صوت تاني على اختيار تاني يبدّل صوتك.

`POST /groups/{groupId}/messages/{messageId}/vote`

```json
{ "option_id": "uuid" }
```

`forum.message.updated` يستبدل الرسالة وفيها `poll`. التصويت ما يتحولش لفوروارد.

## 13. محضر

نفس تحديد الإيميل.

`POST /groups/{groupId}/messages/minutes`

```json
{
  "subject": "محضر الاجتماع",
  "body": "ملخص",
  "message_ids": ["uuid"],
  "mentions": [],
  "delivery": "email"
}
```

`delivery=email` نفس قواعد إيميل الرسائل، والرد JSON فيه `to` و `cc`.

`delivery=download` الرد ملف `application/pdf` باسم `forum-minutes.pdf`.

## 14. جدولة

رسالة: نفس إرسال الرسالة، ومعاه `scheduled_for` وقت في المستقبل. الرسالة متظهرش في الشات لحد المعاد. صاحبها يشوفها في:

`GET /groups/{groupId}/scheduled`

`DELETE /groups/{groupId}/messages/{messageId}/schedule` يلغيها قبل الإرسال.

إعلان: `scheduled_for` مع النشر. `status` يبقى `scheduled` ومتظهرش لغير صاحبه. الإشعار بيحصل في المعاد.

`POST /forums/{forumId}/announcements/{id}/cancel` يلغي إعلان لسه متجدول. صاحب الإعلان بس.

السيرفر يشغّل `forum:dispatch-due` كل دقيقة. الموبايل مش محتاج يعمل حاجة غير إنه يبعَت الوقت ويستنى الرسالة تيجي بالوقت الحقيقي.

## 15. ردود ورياكشن على الإعلان

أي شخص يقدر يفتح المنتدى يقدر يرد ويعمل رياكشن على الإعلان المنشور. الإعلان المتجدول أو الملغي `403`.

على كارت الإعلان:

```json
"replies_count": 2,
"reactions": [
  { "emoji": "👍", "count": 1, "user_ids": ["users.id"] }
]
```

رياكشنك لو `user_ids` فيها id بتاعك. نفس الإيموجي تاني يشيله.

`POST /forums/{forumId}/announcements/{id}/reactions`

```json
{ "emoji": "👍" }
```

المسموح: `👍` `❤️` `😂` `😮` `😢` `🙏`.

الرياكشن مش بيبعت إشعار ومش بيزود عداد الإعلانات. الحدث `forum.announcement.updated` على `private-forum.announcements.{forumId}` يستبدل الكارت وفيه `reactions` و `replies_count`.

الردود:

`GET /forums/{forumId}/announcements/{id}/replies`

```json
[
  {
    "id": "uuid",
    "announcement_id": "uuid",
    "body": "تمام",
    "author": { "id": "users.id", "name": "سعد", "avatar_url": null },
    "created_at": "2026-12-14T09:00:00.000000Z"
  }
]
```

`POST /forums/{forumId}/announcements/{id}/replies`

```json
{ "body": "تمام" }
```

النص حتى ٢٠٠٠ حرف. الرد الجديد يبعت إشعار لصاحب الإعلان فقط، مش لكل المنتدى، ونوعه `forum_announcement_reply`. لو صاحب الإعلان هو اللي رد، مفيش إشعار. الرد مش بيعلّم الإعلان كرسالة جديدة في عداد غير المقروء.

`DELETE /forums/{forumId}/announcements/{id}/replies/{replyId}`

الحذف لصاحب الرد أو أدمن المنتدى. غيرهم `403`.

اعرض الردود تحت الإعلان، والرياكشن على نفس الكارت. `forum.announcement.updated` يحدّث العدد والرياكشن من غير ما تفتح شاشة جديدة. لو شاشة الردود مفتوحة، اعمل `GET` للردود تاني بعد الحدث.

## 16. الضغط على هيدر المجموعة

الهيدر (الاسم وعدد الأعضاء والصورة) قابل للضغط لكل من يقدر يفتح الشات. الشاشة:

- أي عضو يشوف الاسم والصورة وعدد الأعضاء وقائمة الأعضاء.
- الأدمن (`access.can_manage` = true) يقدر يغيّر الاسم والصورة ويضيف أعضاء. لو العلم false اخفي أزرار التعديل والإضافة، والقائمة تفضل ظاهرة.

افتح الشاشة بطلبين:

`GET /groups/{groupId}` للاسم و`icon_url` و`description` و`members_count` و`access`.

`GET /groups/{groupId}/members` للقائمة. نفس المسار متاح لأي عضو يقدر يقرأ المجموعة. الأدمنز أولاً ثم باقي الأسماء.

```json
{
  "user_id": "uuid",
  "id": "uuid",
  "name": "شادي حامد الصبحي",
  "role": "admin",
  "avatar_url": "https://...|null",
  "job_title": "مهندس",
  "branch_name": "الرياض",
  "can_send": true
}
```

`role` إما `admin` أو `member`. لو `avatar_url` فاضية اعرض الحرف الأول من الاسم.

تغيير الاسم: `POST /groups/{groupId}`

```json
{ "name": "ادارة الموارد البشرية" }
```

تغيير الصورة: نفس المسار `multipart` والحقل `icon` (صورة حتى 5MB). الاسم والصورة يتبعتوا مع بعض في نفس الطلب لو الاتنين اتغيروا. الرد فيه `icon_url` و`name` الجديدين. حدّث الهيدر فوراً.

إضافة أعضاء، للأدمن فقط: ابحث بـ `GET /employees?search=` ثم

`POST /groups/{groupId}/members`

```json
{ "user_ids": ["uuid-1", "uuid-2"] }
```

الإضافة بتضم الأسماء الجديدة من غير ما تشيل الموجودين. العضو الجديد دوره `member`، ويتضاف للمنتدى عشان يقدر يفتحه. الرد نفس قائمة الأعضاء. `403` لو اللي ضغط مش أدمن المجموعة. `422` لو القائمة فاضية أو فيها موظف مش موجود.

متستخدمش `PUT /groups/{groupId}/members` لزر الإضافة. الـ PUT بيستبدل القائمة كلها، وأي id مش مبعوت يتشال.

لو الشات أو شاشة الأعضاء مفتوحين وجالك `forum.membership.changed` لنفس `group_id`، اعمل `GET` للمجموعة وللأعضاء تاني وحدّث الاسم والصورة والعدد والقائمة. `change=joined` للعضو الجديد يفتح له المجموعة. `change=removed` أو `group_deleted` يقفل الشات.
