# المنتدى — الرسالة اللي جاية من الويب مش بتظهر على الموبايل

الرسالة من الموبايل بتظهر على الويب لحظيًا. الرسالة من الويب مش بتظهر على الموبايل. البث من السيرفر واحد في الاتجاهين، والويب بيستقبله. الموبايل مش بيعمل listen على قناة الشات.

الدليل الكامل: `docs/FORUM_MOBILE_DEVELOPER_GUIDE.md` قسم 5. الملف ده الإصلاح بس.

## المطلوب

اتنين اشتراك private، والاتنين لازم ينجح `POST /api/v1/forum/broadcasting/auth` قبل ما أي حدث يوصل. مش `/broadcasting/auth`.

الهيدرز على طلب الـ auth: `Authorization: Bearer {jwt}` و `X-Tenant: {tenant}`. البودي form: `socket_id` و `channel_name`.

| القناة (اشترك بالاسم ده) | امتى تفضل مفتوحة | الحدث | بيعمل إيه |
|---|---|---|---|
| `private-forum.group.{groupId}` | طول ما شاشة الشات مفتوحة | `forum.message.created` | يضيف فقاعة الرسالة في الشات المفتوح |
| `private-forum.user.{userId}` | من بعد اللوجين ولحد ما يقفل التطبيق | `forum.group.activity` | يحدّث معاينة المجموعة وعداد غير المقروء في القائمة |

`userId` هو id المستخدم اللي فاتح التطبيق. `groupId` هو مجموعة الشات المفتوحة.

## اللي يتحط في الشات

الحدث اللي يرسم الرسالة هو `forum.message.created` فقط، على قناة المجموعة. الحمولة:

```json
{
  "forum_id": "...",
  "group_id": "...",
  "message": {
    "id": "...",
    "group_id": "...",
    "type": "text",
    "body": "...",
    "sender": { "id": "...", "name": "..." },
    "attachments": [],
    "created_at": "..."
  }
}
```

أضف `message` لآخر الشات لو `group_id` هو الشات المفتوح. لو `message.id` موجود (رد الـ POST بتاع نفس الجهاز)، متضيفوش تاني.

`forum.group.activity` مش رسالة شات. مفيش فيه `message` كامل، وفيه `last_message` للمعاينة، و `unread_count` للمجموعة، و `forum_unread_count` للمنتدى. حط الشارة على الرقمين دول. متزودش 1 على العداد القديم. بيتبعت لكل الأعضاء غير المرسل. لو الموبايل سامع الحدث ده بس، الشات المفتوح مش هيتحدّث.

## اسم الحدث

الباك بيبعت الاسم `forum.message.created` كما هو، مش اسم الكلاس.

- Laravel Echo: النقطة في الأول إلزامية، `.listen('.forum.message.created', cb)`. من غير النقطة الـ callback مش بيتنده.
- `pusher_channels_flutter`: اربط الحدث بالاسم `forum.message.created` من غير نقطة. في `onEvent` قارن `event.eventName` بالاسم ده.

## ليه الإشعار مش بديل

لو الشات مفتوح والتطبيق في الـ foreground، الإشعار المحلي بيتقفل لأن الريل تايم هو اللي يرسم الرسالة. لو الـ listen مش موجود، مفيش فقاعة ومفيش إشعار. الشات المفتوح يعتمد على `forum.message.created`.

## التأكد

1. افتح الشات على الموبايل واتركه مفتوحًا.
2. من لوج الـ socket لازم يظهر اشتراك ناجح في `private-forum.group.{groupId}` و `private-forum.user.{userId}`. لو الـ auth رجع غير 200، الاشتراك فشل ومفيش حدث هيوصل.
3. ابعت رسالة من الويب.
4. الموبايل يستقبل `forum.message.created` ويضيف `payload.message` على الشاشة من غير refresh.
5. ارجع لقائمة المجموعات: `forum.group.activity` يحدّث المعاينة والعداد.
