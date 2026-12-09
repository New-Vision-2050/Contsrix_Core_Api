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

رياكشنك لو `user_ids` فيها id بتاعك. `forum.message.updated` يستبدل الرسالة وفيها `reactions`.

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
