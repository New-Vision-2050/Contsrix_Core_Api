# المنتدى — الضغط على هيدر المجموعة

ملف الموبايل لشاشة المجموعة اللي بتفتح من هيدر الشات. المسارات تحت `api/v1/forum`.

الهيدر: `Authorization: Bearer {jwt}` و `X-Domain: {domain}`.

المسارات القصيرة `/groups/{groupId}` هي المستخدمة هنا. نفس الطلبات تشتغل على `/forums/{forumId}/groups/{groupId}`.

## الهيدر

اسم المجموعة وصورتها وعدد الأعضاء (`members_count`) قابلين للضغط لكل من يقدر يفتح الشات. الضغط يفتح شاشة المجموعة، مش بيفتح قائمة تانية.

لو `icon_url` فاضية اعرض الحرف الأول من الاسم.

## مين يشوف إيه

العلم على المجموعة: `access.can_manage`.

| المستخدم | الشاشة |
|---|---|
| أي عضو يقدر يقرأ المجموعة | الاسم، الصورة، العدد، وقائمة الأعضاء |
| `access.can_manage` = true | نفس الحاجة، ومعاها تغيير الاسم وتغيير الصورة وإضافة أعضاء |
| `access.can_manage` = false | اخفي أزرار التعديل والإضافة. القائمة تفضل ظاهرة |

`403` لو عضو عادي حاول يغيّر الاسم أو الصورة أو يضيف أعضاء.

## فتح الشاشة

طلبين:

`GET /groups/{groupId}`

```json
{
  "id": "uuid",
  "name": "ادارة الموارد البشرية",
  "description": null,
  "icon_url": "https://...|null",
  "members_count": 9,
  "access": {
    "my_role": "admin",
    "can_read": true,
    "can_manage": true
  }
}
```

`my_role` هو `admin` أو `member`. ابنِ أزرار التعديل من `can_manage` فقط.

`GET /groups/{groupId}/members`

القائمة لأي عضو يقدر يقرأ المجموعة. الأدمنز أولاً ثم باقي الأسماء.

```json
{
  "user_id": "uuid",
  "id": "uuid",
  "name": "شادي حامد الصبحي",
  "role": "admin",
  "avatar_url": "https://...|null",
  "job_title": "مهندس",
  "branch_name": "الرياض",
  "email": "shady@example.com",
  "can_send": true
}
```

`role` إما `admin` أو `member`. لو `avatar_url` فاضية اعرض الحرف الأول من `name`. سطر تحت الاسم من `job_title`، ولو فاضي من `branch_name`.

## تغيير الاسم

للأدمن فقط. `POST /groups/{groupId}`

```json
{ "name": "ادارة الموارد البشرية" }
```

الاسم مطلوب، وحتى ٢٥٥ حرف. `422` لو فاضي.

## تغيير الصورة

للأدمن فقط. نفس المسار `POST /groups/{groupId}` كـ `multipart/form-data`. الحقل `icon` صورة حتى 5MB.

لو الاسم والصورة اتغيروا مع بعض، ابعتهم في نفس الطلب: `name` و `icon`.

الرد فيه `name` و `icon_url` الجديدين. حدّث هيدر الشات فوراً من الرد.

## إضافة أعضاء

للأدمن فقط.

البحث: `GET /employees?search=`

```json
{ "id": "uuid", "name": "سعد عادل مشعل", "job_title": "مهندس", "avatar_url": null }
```

ثم `POST /groups/{groupId}/members`

```json
{ "user_ids": ["uuid-1", "uuid-2"] }
```

الإضافة بتضم الأسماء الجديدة وبسيّب الأعضاء الحاليين. متبعتش القائمة كلها. العضو الجديد دوره `member`، ويتضاف للمنتدى عشان يقدر يفتح المجموعة. لو الـ id موجود بالفعل في المجموعة بيتساب زي ما هو.

الرد نفس قائمة الأعضاء بعد الإضافة. حدّث العدد في الهيدر من طول القائمة، أو اعمل `GET /groups/{groupId}` تاني.

`403` لو اللي بعت مش أدمن. `422` لو `user_ids` فاضية أو فيها موظف مش موجود.

متستخدمش `PUT /groups/{groupId}/members` لزر الإضافة. الـ PUT بيستبدل القائمة كلها، وأي id مش مبعوت يتشال من المجموعة.

## التحديث المباشر

الحدث `forum.membership.changed` على `private-forum.user.{userId}`.

```json
{ "forum_id": "uuid", "group_id": "uuid", "change": "updated" }
```

لو الشات أو شاشة المجموعة مفتوحين ونفس `group_id`:

- اعمل `GET /groups/{groupId}` و `GET /groups/{groupId}/members` تاني.
- حدّث الاسم والصورة والعدد والقائمة.

`change` والقيمة اللي تتعمل:

| `change` | الموبايل |
|---|---|
| `updated` | حدّث الهيدر وقائمة الأعضاء |
| `joined` | العضو الجديد يفتح له المجموعة |
| `removed` | اقفل الشات |
| `group_deleted` | اقفل الشات |
