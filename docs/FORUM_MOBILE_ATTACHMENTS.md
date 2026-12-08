# المنتدى — رفع أكتر من ملف في رسالة واحدة

في شات المجموعة، الصور والملفات تتبعت **دفعة واحدة** في رسالة واحدة. الرد فيه مصفوفة `attachments`، والواجهة تعرض كل عنصر فيها.

الصوت لسه ملف واحد. مش داخل الدفعة.

المسار: `POST /api/v1/forum/forums/{forumId}/groups/{groupId}/messages`

`Content-Type: multipart/form-data`

## الحقول

| الحقل | الصورة `type=image` | الملف `type=file` |
|---|---|---|
| `attachments[]` | من 1 إلى 10 صور، كل صورة 10MB | من 1 إلى 10 ملفات، كل ملف 20MB |
| `attachment` | نفس الحدود، ملف واحد. للتوافق مع النسخة القديمة | نفس الشيء |
| `body` | اختياري، كابشن للرسالة كلها | اختياري |
| `reply_to_id` | اختياري | اختياري |

ابعت `attachments[]` أو `attachment`. لو الاتنين فاضيين: `422` ورسالة `attachment_required`. أكتر من 10 ملفات: `422`.

الصوت `type=voice` يفضل `attachment` واحد (m4a / aac / mp3 / ogg / wav / webm، حد 20MB) مع `duration_seconds`. متبعتش `attachments[]` مع الصوت.

لو الدفعة كلها صور، `type=image`. لو فيها ملف مش صورة، `type=file` حتى لو معاها صور. المجموعة لازم تكون مسموح لها بالنوع (`allow_images` أو `allow_files`، ويظهر في `access.allowed_message_types`).

## مثال

```
type=file
body=مستندات الزيارة
attachments[]=<file1.pdf>
attachments[]=<file2.pdf>
attachments[]=<photo.jpg>
reply_to_id=<uuid اختياري>
```

## الرد

رسالة واحدة. كل الملفات في `attachments`:

```json
{
  "id": "uuid",
  "type": "file",
  "body": "مستندات الزيارة",
  "attachments": [
    { "id": 1, "url": "https://...", "name": "file1.pdf", "mime_type": "application/pdf", "type": "file", "size": 120000 },
    { "id": 2, "url": "https://...", "name": "file2.pdf", "mime_type": "application/pdf", "type": "file", "size": 98000 },
    { "id": 3, "url": "https://...", "name": "photo.jpg", "mime_type": "image/jpeg", "type": "image", "size": 240000 }
  ]
}
```

`type` على المرفق هو `image` أو `file` أو `voice` حسب الـ mime. اعرض كل عنصر لوحده جوه نفس الفقاعة: صورة لو `type` أو الـ mime صورة، وصف ملف قابل للفتح لغير كده.

## السوكيت

`forum.message.created` على `private-forum.group.{groupId}` بيبعت نفس الرسالة وفيها `attachments` كاملة. متستناش مرفق واحد.

معاينة قائمة المجموعات (`last_message.preview`) بتفضل سطر واحد. الملف من غير نص يظهر باسم النوع (صورة / ملف)، مش قائمة بأسماء الملفات.

## إرسال الرسائل بالبريد

أي رسالة في المجموعة تقدر تتبعت على إيميل حساب كونستريكس من جدول `users`. العنوان في الإيميل هو `subject` كما كتبه المستخدم. صاحب الرسالة هو To، والمنشن CC. لو الرسالة رسالتك أو المنشن نفس حسابك، الإيميل يتبعت على بريدك في كونستريكس برضه.

نفس الطلب يشتغل على رسالة واحدة أو على مجموعة رسائل متحددة (لحد 10).

`POST /api/v1/forum/groups/{groupId}/messages/email`

`POST /api/v1/forum/forums/{forumId}/groups/{groupId}/messages/email`

`Content-Type: application/json`

```json
{
  "subject": "تقرير الزيارة",
  "body": "مرفق أدناه الرسائل المطلوبة من المجموعة.",
  "message_ids": ["uuid-1", "uuid-2", "uuid-3"],
  "mentions": ["uuid-عضو-للنسخة"]
}
```

| الحقل | مطلوب | المعنى |
|---|---|---|
| `subject` | نعم | عنوان الإيميل |
| `body` | نعم | النص اللي كتبه المستخدم |
| `message_ids` | نعم | من 1 إلى 10 رسائل من نفس المجموعة. ترتيب الإيميل حسب وقت الرسالة |
| `mentions` | لا | ids من `users`. إيميلاتهم CC. لو مفيش صاحب رسالة غيرك، الإيميلات دي تبقى To |

الرد:

```json
{
  "subject": "تقرير الزيارة",
  "to": ["sender@company.com"],
  "cc": ["colleague@company.com"],
  "message_ids": ["uuid-1", "uuid-2", "uuid-3"]
}
```

الإيميل يخرج من بريد كونستريكس، و `Reply-To` هو إيميل حساب اللي بعت. جوه الإيميل النص المكتوب، وبعده اقتباس كل رسالة: اسم صاحبها، وقتها، نصها، وروابط المرفقات.

`422` لو رسالة من المجموعة مش موجودة، أو مفيش مستلم غيرك (لا صاحب رسالة ولا منشن). `403` لو المستخدم مش قادر يفتح المجموعة. `502` لو خادم البريد رفض الإرسال.

في الشات:

- من قائمة الرسالة: **إرسال بالبريد** يفتح النموذج على الرسالة دي.
- من زر البريد في رأس الشات: وضع تحديد. المستخدم يعلّم الرسائل (مثلاً 3) وبعدين يبعت. النموذج فيه العنوان والنص وخانة `@` للنسخة.
