# المنتدى — رد وتعديل وحذف الرسالة (الويب)

الشات في `Constrix_Base/modules/forums/chat/GroupChatView.tsx` منفّذ. العقد مع الـ API واحد مع الموبايل: `docs/FORUM_MOBILE_MESSAGE_ACTIONS.md`.

## اللي يظهر في الشات

- مرور الماوس على الفقاعة يظهر زر القائمة. على الشاشة الضيقة الزر ظاهر من غير مرور.
- **رد** لأي رسالة مش محذوفة، لو المستخدم يقدر يرسل. شريط فوق صندوق الكتابة: «الرد على {الاسم}» ومختصر الرسالة، و X يلغي الرد.
- **تعديل** لرسالة المستخدم نفسه لو نوعها نص. الشريط يبقى «تعديل الرسالة» والنص القديم ينزل في الخانة. الحفظ يبعت `PUT`. X يفضي الخانة.
- **حذف** لرسالة المستخدم نفسه. تأكيد، وبعدها الفقاعة تتحول لنص مايل: «تم حذف هذه الرسالة». الصف مش بيتشال.
- الاقتباس جوه الفقاعة. الضغط عليه يعمل سكرول للرسالة الأصلية لو كانت محمّلة.
- «تم التعديل» تظهر قبل الساعة.

## الطلبات

العميل في `modules/forums/chat/api.ts` بيستخدم المسار المختصر `/groups/{groupId}/...`.

| الفعل | الطلب |
|---|---|
| رد | `POST /groups/{groupId}/messages` فورم، ومعاه `reply_to_id` |
| تعديل | `PUT /groups/{groupId}/messages/{messageId}` وجسم `{ "body" }` |
| حذف | `DELETE /groups/{groupId}/messages/{messageId}` والرد هو الرسالة بعد الحذف |

الاستبدال في الكاش: `replaceChatMessage` في `hooks.ts`. متستخدمش المسح القديم للفقاعة.

## السوكيت

والشات مفتوح، `realtime.ts` يسمع على `private-forum.group.{groupId}`:

- `forum.message.updated` يستبدل الفقاعة.
- `forum.message.deleted` يستبدل الفقاعة من `message`. متمسحش الصف لو الحدث جه من غير `message` قديم؛ الحدث الجديد دايمًا فيه `message`.

التعديل والحذف مش بيزودوا شارة غير المقروء.

## الترجمة

المفاتيح في `messages/groups/forums-module/index.ts` تحت `chat`: `reply`، `edit`، `delete`، `deleted`، `edited`، `replyingTo`، `editing`، `deleteTitle`، `deleteBody`.
