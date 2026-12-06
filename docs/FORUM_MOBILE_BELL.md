# المنتدى — جرس التوب بار + ستارة الإشعارات

الويب يحدّث الجرس لحظيًا. على الموبايل الجرس ثابت، والستارة فاضية. السيرفر بيبعت الاتنين مع بعض لكل رسالة وإعلان ومنتدى جديد. التطبيق لازم يرسم الاتنين.

| المسار | إمتى | بيعمل إيه |
|---|---|---|
| Reverb (WebSocket) | التطبيق مفتوح والسوكيت متوصل | يحدّث شارة الجرس ويضيف صف في القائمة |
| FCM | التطبيق في الخلفية أو مقفول، وكمان وهو مفتوح | يرسم البانر في ستارة النظام |

مفيش endpoint لصندوق إشعارات. الجرس يتجمع محليًا من `GET /forums` ومن أحداث السوكيت. الستارة من حمولة Firebase.

الدليل الكامل: `docs/FORUM_MOBILE_DEVELOPER_GUIDE.md` قسم 5 و 6. فقاعة الشات المفتوح: `docs/FORUM_MOBILE_REALTIME_LISTEN.md`. تسجيل التوكن والقناة: `docs/FORUM_MOBILE_PUSH.md`.

## الجرس يفضل سامع من بعد اللوجين

الاشتراك مش مربوط بشاشة المنتدى. من بعد اللوجين ولحد قفل التطبيق أو تسجيل الخروج.

اتنين private، والاتنين لازم ينجح `POST /api/v1/forum/broadcasting/auth` قبل ما أي حدث يوصل. مش `/broadcasting/auth`.

الهيدرز: `Authorization: Bearer {jwt}` و `X-Tenant: {tenant}`. البودي form: `socket_id` و `channel_name`.

| القناة | امتى | الحدث اللي يغذّي الجرس |
|---|---|---|
| `private-forum.user.{userId}` | طول ما المستخدم داخل | `forum.group.activity` و `forum.list.changed` |
| `private-forum.announcements.{forumId}` | لكل منتدى راجع من `GET /forums` | `forum.announcement.published` |

`userId` هو id المستخدم اللي فاتح التطبيق. بعد `GET /api/v1/forum/forums` اشترك في قناة إعلانات كل منتدى ظاهر. لو منتدى اتشال من القائمة، اخرج من قناته.

اسم الحدث كما يبعته الباك، من غير نقطة، مع `pusher_channels_flutter`: `forum.group.activity`. مع Laravel Echo النقطة إلزامية: `.listen('.forum.group.activity', cb)`.

## الشارة

عند فتح التطبيق وبعد الرجوع من الخلفية:

`GET /api/v1/forum/forums`

شارة الجرس = مجموع `unread_count` لكل المنتديات. الرقم ده رسائل غير مقروءة فقط. إعلانات المنتدى ليها عدّادها على شاشة الإعلانات، ومش بتتحط على شارة صف المنتدى.

وبعدها الأحداث تزود الشارة من غير ما تعمل refetch كل مرة:

| الحدث | الشارة |
|---|---|
| `forum.group.activity` | حط شارة المجموعة على `unread_count`، وشارة المنتدى على `forum_unread_count`. متزودش 1 على الرقم القديم |
| `forum.announcement.published` | متزودش شارة المنتدى. زود عدّاد الإعلانات فقط، إلا لو شاشة إعلانات المنتدى ده مفتوحة |
| `forum.list.changed` و `change` = `published` | اعمل `GET /forums` من جديد وخد المجموع |

لو الشات أو شاشة الإعلانات مفتوحة، متزودش الشارة. علّم المقروء فورًا:

- رسالة: `POST /api/v1/forum/forums/{forumId}/groups/{groupId}/read`
- إعلان: `POST /api/v1/forum/forums/{forumId}/announcements/read` بالبودي `{ "ids": ["{announcementId}"] }`

الرد فيه `unread_count`. استخدمه للمنتدى ده، ومتجمع الشارة من مجموع المنتديات.

## صفوف الجرس

القائمة المحلية. كل صف جديد يتحط فوق. لو نفس `message_id` أو `announcement_id` موجود، متضيفوش تاني.

`forum.group.activity`:

```json
{
  "forum_id": "...",
  "group_id": "...",
  "group_name": "مهندسو المواقع",
  "last_message": {
    "id": "...",
    "type": "text",
    "preview": "تم رفع تقرير الزيارة",
    "sender": { "id": "...", "name": "أحمد" },
    "created_at": "..."
  }
}
```

العنوان: `group_name`. النص: `{sender.name}: {preview}`. الضغط يفتح المنتدى ثم شات المجموعة، وبعدها طلب الـ read. الرد فيه `unread_count: 0` للمجموعة و `forum_unread_count` للمنتدى. حط الشارة على `forum_unread_count`. متسيبش الرقم القديم وتزود عليه: لو الشارة كانت ٨ والإشعارات اختفت من غير ما العداد يتصفر، الرسالة الجاية هتبان ٩.

`forum.announcement.published`:

```json
{
  "forum_id": "...",
  "announcement": {
    "id": "...",
    "title": "...",
    "body": "...",
    "author": { "id": "...", "name": "..." },
    "created_at": "..."
  }
}
```

العنوان: `announcement.title`. النص: `announcement.body`. الضغط يفتح إعلانات المنتدى، وبعدها `announcements/read` بالـ id ده.

`forum.list.changed` لما `change` يكون `published`:

```json
{ "forum_id": "...", "forum_name": "...", "change": "published" }
```

صف بعنوان `forum_name`. الضغط يفتح صفحة المنتدى. قبل التنقّل اعمل `GET /forums` لو الـ id مش في القائمة المخزّنة.

أول فتح للجرس قبل ما يوصل أي حدث: اعرض صفوف `GET /forums` اللي `unread_count` بتاعها أكبر من صفر. العنوان اسم المنتدى، والنص `last_message.preview`.

## الستارة

نفس الحدث اللي يحرّك الجرس يتبعت كمان Firebase. الاتنين مستقلين. وصول السوكيت مش بيعرض الستارة، ووصول Firebase مش بيحدّث الجرس لوحده والتطبيق مفتوح.

التوكن: `POST /api/v1/users/update-fcm-token` بعد اللوجين وعند `onTokenRefresh`.

```json
{ "fcm_token": "{token}" }
```

من غير 200 السيرفر بيتخطى الجهاز والستارة مش هتوصل.

القناة `constrix_push` بأهمية high وصوت، قبل أي إشعار. السيرفر بيبعت `android.notification.channel_id` = `constrix_push`. القناة الافتراضية في المانيفست تفضل موجودة:

```xml
<meta-data
    android:name="com.google.firebase.messaging.default_notification_channel_id"
    android:value="constrix_push" />
```

السيرفر مش بيبعت أيقونة `ic_notification`. أندرويد يستخدم أيقونة التطبيق. `title` و `body` في `notification`، ونص الرسالة هو اسم المرسل والمعاينة. قيم `data` كلها نصوص.

| `data.type` | باقي `data` | عنوان الستارة | عند الضغط |
|---|---|---|---|
| `forum_message` | `forum_id`, `group_id`, `message_id`, `forum_message_type`, `user_id` | اسم المجموعة | افتح المنتدى ثم شات المجموعة |
| `forum_announcement` | `forum_id`, `announcement_id`, `user_id` | عنوان الإعلان | افتح إعلانات المنتدى |
| `forum_published` | `forum_id`, `user_id` | اسم المنتدى | افتح صفحة المنتدى |

`forum_message_type` يكون `text` أو `image` أو `voice` أو `file`.

والتطبيق في الخلفية أو مقفول، حمولة `notification` كافية والنظام يعرض الستارة.

والتطبيق مفتوح، أندرويد مش بيعرض إشعار Firebase. اعرض إشعار محلي بنفس `title` و `body` على قناة `constrix_push`. على iOS فعّل البانر في المقدمة: `setForegroundNotificationPresentationOptions(alert: true, badge: true, sound: true)`.

لو نفس الشات مفتوح، أو شاشة إعلانات نفس الإعلان مفتوحة، متعملش بانر. السوكيت هو اللي يرسم المحتوى، وطلب الـ read هو اللي يصفر عدّاد الصف ده.

متزودش شارة الجرس من السوكيت ومن Firebase لنفس العنصر. المفتاح: `message_id` للرسالة، و `announcement_id` للإعلان، و `forum_id` مع النوع `forum_published` للمنتدى الجديد. السوكيت هو مصدر الجرس والتطبيق متوصل. Firebase مصدر الستارة. لو الإشعار وصل والسوكيت كان قاطع، حدّث الجرس من `data` مرة واحدة، ولما التطبيق يرجع للواجهة اعمل `GET /forums` وخد مجموع `unread_count` كرقم الشارة الصح.

## التأكد

1. سجّل الدخول واترك التطبيق على أي شاشة غير المنتدى.
2. اللوج فيه اشتراك ناجح في `private-forum.user.{userId}` وفي `private-forum.announcements.{forumId}` لكل منتدى، وطلب `update-fcm-token` راجع 200.
3. ابعت رسالة من الويب. شارة الجرس تزيد واحد، وصف جديد يظهر بعنوان المجموعة ونص المعاينة، والبانر يظهر في الستارة.
4. اضغط الصف أو البانر. التطبيق يفتح شات المجموعة، والشارة تنقص.
5. انشر إعلان بإشعار مفعّل. الجرس والستارة يظهروا، والضغط يفتح الإعلانات.
6. افتح نفس الشات وابعث رسالة تانية. الفقاعة تظهر، ومن غير بانر ومن غير زيادة في الشارة.
7. اقفل التطبيق وابعث رسالة. الستارة تظهر والتطبيق مقفول. بعد الفتح الشارة تساوي مجموع `unread_count`.
