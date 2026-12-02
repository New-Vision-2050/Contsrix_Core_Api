# المنتدى — ستارة إشعارات Firebase

الرسالة بتوصل للداشبورد. على الموبايل الستارة فاضية. البث من السيرفر موجود. التطبيق مش مسجّل التوكن، وأندرويد مش بيرسم بانر Firebase والتطبيق مفتوح.

الدليل الكامل: `docs/FORUM_MOBILE_DEVELOPER_GUIDE.md` قسم 6. الملف ده شغل التطبيق بس.

## المطلوب من التطبيق

### 1. تسجيل التوكن

من غير التوكن السيرفر بيتخطى المستخدم ومفيش إشعار يتبعت.

`POST /api/v1/users/update-fcm-token`

الهيدرز: `Authorization: Bearer {jwt}` و `X-Tenant: {tenant}`.

```json
{ "fcm_token": "{token}" }
```

ابعت التوكن بعد اللوجين الناجح، وعند تغيّر التوكن (`onTokenRefresh`). لو الطلب مش 200، الستارة مش هتوصل.

### 2. قناة أندرويد

الباك بيبعت الإشعار على القناة `constrix_push` بأولوية عالية، وفي الحمولة `channel_id` بنفس الاسم. القناة لازم تتعمل في التطبيق قبل أي إشعار، بأهمية high وصوت. لو القناة مش موجودة، أندرويد 8+ مش بيعرض البانر.

في `AndroidManifest.xml`:

```xml
<meta-data
    android:name="com.google.firebase.messaging.default_notification_channel_id"
    android:value="constrix_push" />
```

متستخدمش أيقونة اسمها `ic_notification`. الملف ده مش موجود في التطبيق، والباك مبقاش يبعتها.

### 3. والتطبيق مفتوح

أندرويد مش بيعرض إشعار Firebase لو التطبيق في المقدمة. اعرض إشعار محلي بنفس `notification.title` و `notification.body` على قناة `constrix_push`.

على iOS فعّل عرض البانر في المقدمة:

`setForegroundNotificationPresentationOptions(alert: true, badge: true, sound: true)`.

لو نفس الشات (أو شاشة الإعلانات نفسها) مفتوح، متتعرضش الإشعار المحلي. الريل تايم هو اللي يرسم الرسالة. التفاصيل في `docs/FORUM_MOBILE_REALTIME_LISTEN.md`.

والتطبيق في الخلفية أو مقفول، حمولة `notification` كافية والنظام يعرض الستارة. متستبدلهاش بتنبيه تاني.

## الحمولة

`title` و `body` في `notification`. قيم `data` كلها نصوص.

| `data.type` | باقي `data` | عند الضغط |
|---|---|---|
| `forum_message` | `forum_id`, `group_id`, `message_id`, `forum_message_type`, `user_id` | افتح المنتدى ثم شات المجموعة |
| `forum_announcement` | `forum_id`, `announcement_id`, `user_id` | افتح إعلانات المنتدى |
| `forum_published` | `forum_id`, `user_id` | افتح صفحة المنتدى |

`forum_message_type` يكون `text` أو `image` أو `voice` أو `file`. المفتاح القديم `message_type` محجوز عند Firebase والرسالة كانت بترجع قبل ما توصل.

لو `forum_id` مش في القائمة المخزّنة، اعمل `GET /forums` قبل التنقّل.

## التأكد

1. سجّل الدخول واترك التطبيق مفتوحًا مرة عشان القناة تتتعمل والتوكن يتبعت.
2. من اللوج لازم طلب `update-fcm-token` يرجع 200.
3. اقفل التطبيق أو سيّبه في الخلفية، وابعت رسالة من الويب. الستارة تظهر بعنوان المرسل ونص الرسالة.
4. افتح التطبيق على شاشة غير الشات، وابعت رسالة. الإشعار المحلي يظهر في الستارة.
5. افتح نفس الشات. الرسالة تظهر في الشات من غير بانر.
