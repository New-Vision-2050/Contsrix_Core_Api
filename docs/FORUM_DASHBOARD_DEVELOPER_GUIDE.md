# Forum (المنتدى) — Dashboard Developer Guide

A company has **many forums**. This is the management side: create a forum, assign admins and members, create groups, publish announcements, review reports, read the activity log. Chat itself is mobile-only — see `docs/FORUM_MOBILE_DEVELOPER_GUIDE.md`.

Sidebar entry: **الموارد البشرية → المنتديات**.

Backend: Laravel REST. No WebSocket or push on this side — every screen here is a normal list/CRUD request.

Postman: `Forum_API.postman_collection.json` (folder **Forums**, "Forums (multi-forum)" sub-folder has the dashboard requests).

Full screen-by-screen UI spec (fields, copy, modal layout): `docs/FORUM_DASHBOARD_FRONTEND_SPEC.md`. This guide is the condensed API reference, same shape as the mobile guide.

---

## 1. Common

**Base URL:** `{{base_url}}/api/v1/forum`

**Required headers (all endpoints):**

| Header | Value |
|--------|-------|
| `Authorization` | `Bearer {jwt}` |
| `X-Tenant` | company (tenant) id |
| `Accept` | `application/json` |
| `Accept-Language` | `ar` / `en` |
| `Content-Type` | `application/json`, or `multipart/form-data` when a logo/icon/attachment is sent |

**Response envelope:**

```json
{ "code": "SUCCESS_WITH_SINGLE_PAYLOAD_OBJECT", "message": null, "payload": { } }
```

Lists use `SUCCESS_WITH_LIST_PAYLOAD_OBJECTS`, `payload` as an array, plus `pagination`: `{ "page", "next_page", "last_page", "result_count" }`. Some lists also return a sibling `stats` object for KPI cards. Errors: `403`, `404`, `422` (`errors` per field).

**Who can open this module**

Don't call a separate "forum permissions" endpoint. Read `permissions[].key` off **`GET /api/v1/users/me`** (same list as `GET /api/v1/users/my-permissions`) and show/hide each button from the table in section 3.

| Caller | Can |
|--------|-----|
| Role with `FORUM_LIST` | Open **إدارة المنتديات**, including drafts and archived forums |
| Role with `FORUM_CREATE` | **إنشاء منتدى** |
| Role with another `FORUM_*` key | Only the matching screen/action |
| No forum permission | No sidebar entry. They use the mobile app |

A company admin passes every forum permission check and every per-forum admin check, on every forum.

---

## 2. What changed

| Before | Now |
|--------|-----|
| One implicit forum per company | A company has many named forums (`name`, `logo_url`, `description`, `visibility`) |
| One admin for the only forum | Forum admins assigned per forum, with `can_manage_groups` / `can_publish_announcements` flags |
| Groups/announcements belonged to the company | Both belong to a `forum_id` |
| `GET /overview`, `/groups`, `/announcements` (unscoped) | Same resources, now under `/forums/{forumId}/...`. The old unscoped routes still work and read/write the company's first forum — new dashboard work should not use them |

---

## 3. Permissions → buttons

| Button / screen | `permissions[].key` |
|------------------|---------------------|
| إنشاء منتدى | `FORUM_CREATE` |
| إدارة المنتديات (list) | `FORUM_LIST` |
| فتح منتدى | `FORUM_VIEW` |
| حفظ إعدادات المنتدى | `FORUM_UPDATE` |
| أرشفة المنتدى | `FORUM_ARCHIVE` |
| استعادة المنتدى | `FORUM_RESTORE` |
| إنشاء مجموعة | `FORUM_GROUP_CREATE` |
| تعديل مجموعة / صلاحيات الإرسال | `FORUM_GROUP_UPDATE` |
| أرشفة مجموعة | `FORUM_GROUP_ARCHIVE` |
| استعادة مجموعة | `FORUM_GROUP_RESTORE` |
| حذف مجموعة | `FORUM_GROUP_DELETE` |
| أعضاء المنتدى/المجموعة — فتح | `FORUM_MEMBER_LIST` |
| أعضاء المنتدى/المجموعة — حفظ | `FORUM_MEMBER_UPDATE` |
| أدمنز المنتدى — فتح | `FORUM_ADMIN_LIST` |
| أدمنز المنتدى — حفظ | `FORUM_ADMIN_UPDATE` |
| نشر إعلان | `FORUM_ANNOUNCEMENT_CREATE` |
| تعديل إعلان | `FORUM_ANNOUNCEMENT_UPDATE` |
| حذف إعلان | `FORUM_ANNOUNCEMENT_DELETE` |
| البلاغات (list) | `FORUM_REPORT_LIST` |
| اعتماد إجراء البلاغ | `FORUM_REPORT_UPDATE` |
| سجل النشاط | `FORUM_ACTIVITY_LIST` |

Assign the keys to a role, then run `php artisan permissions:update-names --create-missing --force` once. A user only sees the key in `me` after the role is assigned.

A company's first forum is reachable through the old unscoped routes even without these keys — do not rely on that for new screens.

---

## 4. Endpoints

### 4.1 Forums list (manage) — `GET /forums?scope=manage`

Query: `page`, `per_page`, `search`, `status` (`draft|active|archived`), `visibility` (`company|scoped`), `branch_id`. Requires `FORUM_LIST`.

```json
{
  "id": "uuid",
  "name": "منتدى إدارة المشاريع",
  "description": "...",
  "logo_url": "https://...|null",
  "visibility": "company",
  "branch_ids": [],
  "project_ids": [],
  "status": "active",
  "groups_count": 6,
  "members_count": 48,
  "admins_count": 2,
  "open_reports_count": 1,
  "last_activity_at": "2026-11-22T09:18:00.000000Z",
  "my_role": "owner|admin|null",
  "created_at": "2026-11-01T08:00:00.000000Z"
}
```

Sibling keys on the list response:

```json
{
  "can_create": true,
  "stats": { "total": 9, "active": 6, "open_reports": 3, "archived": 1 },
  "pagination": { "page": 1, "next_page": null, "last_page": 1, "result_count": 9 }
}
```

`scope=manage` is the dashboard list (drafts and archived included, gated by `FORUM_LIST`). `scope=visible` (the default) is the mobile list — do not use it here.

### 4.2 Create forum — `POST /forums`

Requires `FORUM_CREATE`. `multipart/form-data` when `logo` is attached, otherwise JSON.

| Field | Required | Notes |
|-------|----------|-------|
| `name` | yes | |
| `description` | yes | |
| `details` | no | Longer text shown after `description` |
| `visibility` | yes | `company` or `scoped` |
| `branch_ids` | when `scoped` | at least one branch **or** one project |
| `project_ids` | when `scoped` | |
| `admins` | when `status` is `published` | `[ { "user_id", "can_manage_groups": true, "can_publish_announcements": true } ]` |
| `member_ids` | no | |
| `notify_members` | no | default `false`. `true` sends mobile push `forum_published` |
| `status` | no | `published` (default) or `draft` |
| `logo` | no | PNG/JPG ≤ 5MB |

`422` when `name`/`description` is empty, `scoped` has no branch and no project, or `published` has no admin. A `draft` does not appear on mobile (`scope=visible`) until published.

### 4.3 Forum detail, update, archive — all require the matching key

| Method | Path | Permission |
|--------|------|------------|
| GET | `/forums/{forumId}` | `FORUM_VIEW`. Payload is the forum object plus `details`, `admins[]`, `member_ids[]` |
| POST | `/forums/{forumId}` | `FORUM_UPDATE`. Same fields as create, all optional, no `status` |
| POST | `/forums/{forumId}/archive` | `FORUM_ARCHIVE`. No body. Sets `status=archived`, hidden on mobile, groups/messages kept |
| POST | `/forums/{forumId}/restore` | `FORUM_RESTORE`. No body. Sets `status=active` |

### 4.4 Admins — `GET/PUT /forums/{forumId}/admins`

`GET` requires `FORUM_ADMIN_LIST`:

```json
{ "user_id": "uuid", "name": "أحمد سامي", "email": "...", "job_title": "...", "branch_name": "...", "can_manage_groups": true, "can_publish_announcements": true }
```

`PUT` requires `FORUM_ADMIN_UPDATE`, **replaces** the admin list:

```json
{ "admins": [ { "user_id": "uuid", "can_manage_groups": true, "can_publish_announcements": true } ] }
```

Company admins are never removed by this, even if omitted.

### 4.5 Members — `GET/PUT /forums/{forumId}/members`

`GET` (`FORUM_MEMBER_LIST`), query `search`, `branch_id`, `group_id`:

```json
{ "user_id": "uuid", "name": "أحمد سامي", "employee_number": "EMP-1024", "branch_name": "...", "forum_role": "admin|member", "groups": [ { "id": "uuid", "name": "مهندسو المواقع", "role": "member" } ], "status": "active" }
```

`PUT` (`FORUM_MEMBER_UPDATE`), **replaces** the forum member list. Removing an id removes that person from every group in the forum:

```json
{ "member_ids": ["uuid", "uuid"] }
```

`PUT /forums/{forumId}/members/{userId}/groups` (`FORUM_MEMBER_UPDATE`) replaces one member's group memberships inside this forum. A group omitted here drops them from that group:

```json
{ "groups": [ { "group_id": "uuid", "role": "member" }, { "group_id": "uuid", "role": "admin" } ] }
```

### 4.6 Groups — same object as mobile, plus dashboard fields

| Method | Path | Permission |
|--------|------|------------|
| GET | `/forums/{forumId}/groups?search=&status=&send_permission=&page=&per_page=` | `FORUM_GROUP_LIST`. Sibling `stats`: `{ "total", "active", "archived", "admins_only" }` |
| POST | `/forums/{forumId}/groups` | `FORUM_GROUP_CREATE`. Multipart when `icon` attached |
| GET | `/forums/{forumId}/groups/{id}` | `FORUM_GROUP_VIEW` |
| POST / PUT | `/forums/{forumId}/groups/{id}` | `FORUM_GROUP_UPDATE`. POST when uploading `icon` |
| DELETE | `/forums/{forumId}/groups/{id}` | `FORUM_GROUP_DELETE` |
| POST | `/forums/{forumId}/groups/{id}/archive` | `FORUM_GROUP_ARCHIVE`. No body |
| POST | `/forums/{forumId}/groups/{id}/restore` | `FORUM_GROUP_RESTORE`. No body |
| GET | `/forums/{forumId}/groups/{id}/members` | `FORUM_MEMBER_LIST` |
| PUT | `/forums/{forumId}/groups/{id}/members` | `FORUM_MEMBER_UPDATE`. Replaces that group's members: `{ "members": [ { "user_id", "role": "admin|member" } ] }` |
| PUT | `/forums/{forumId}/groups/{id}/send-settings` | `FORUM_GROUP_UPDATE` |

Group create/update fields: `name` (required on create), `description`, `icon`, `show_name_in_chat`, `category`. Defaults on create: `send_permission=all_members`, `allow_images`/`allow_voice`/`allow_files` all `true`, `status=active`, `show_name_in_chat=true`.

Send-settings body:

```json
{ "send_permission": "admins_only|all_members|specific_members", "allowed_user_ids": ["uuid"], "allow_images": false, "allow_voice": true, "allow_files": true }
```

`allowed_user_ids` only applies when `send_permission=specific_members`. Group admins can always send; the API rejects ids that are not group members.

### 4.7 Announcements (dashboard view)

| Method | Path | Permission |
|--------|------|------------|
| GET | `/forums/{forumId}/announcements?page=&per_page=&search=&status=` | None of the create/update/delete keys — same list mobile reads, but dashboard rows skip `is_read`. Sibling `stats`: `{ "total", "published", "drafts" }` |
| POST | `/forums/{forumId}/announcements` | `FORUM_ANNOUNCEMENT_CREATE`. Multipart when `attachments[]` attached |
| POST | `/forums/{forumId}/announcements/{id}` | `FORUM_ANNOUNCEMENT_UPDATE`. Same fields, edits a draft or re-publishes |
| DELETE | `/forums/{forumId}/announcements/{id}` | `FORUM_ANNOUNCEMENT_DELETE`. Allowed on a draft or a published announcement |

Create/update fields: `title`, `body` (both required), `status` (`published|draft`), `notify` (ignored for drafts; `true` sends mobile push `forum_announcement` to everyone who can see the forum except the author), `attachments[]` (image ≤10MB, file ≤20MB, audio ≤20MB: m4a/aac/mp3/ogg/wav/webm).

### 4.8 Reports — `GET /forums/{forumId}/reports`, `POST .../reports/{reportId}/resolve`

`GET` (`FORUM_REPORT_LIST`), query `search`, `status`, `group_id`. Sibling `stats`: `{ "new", "in_review", "resolved", "closed" }`.

```json
{
  "id": "uuid",
  "group_id": "uuid",
  "group_name": "مهندسو المواقع",
  "message_id": "uuid",
  "message": { "id": "uuid", "type": "text", "body": "...", "sender": { "id": "uuid", "name": "..." }, "attachments": [], "created_at": "..." },
  "reason": "محتوى غير مناسب",
  "reporter": { "id": "uuid", "name": "..." },
  "status": "new",
  "created_at": "..."
}
```

`resolve` (`FORUM_REPORT_UPDATE`):

```json
{ "action": "delete_message|keep_message", "note": "سبب الإجراء (required)" }
```

`delete_message` deletes the chat message for everyone (mobile receives `forum.message.deleted`) and sets `status=closed`. `keep_message` sets `status=resolved` and leaves the message untouched. Both write an activity row.

### 4.9 Activity log — `GET /forums/{forumId}/activity`

Requires `FORUM_ACTIVITY_LIST`. Query: `search`, `actor_id`, `action`, `from`, `to`.

```json
{
  "id": "uuid",
  "action": "group.send_settings_updated",
  "action_label": "تغيير صلاحية الإرسال",
  "actor": { "id": "uuid", "name": "..." },
  "target_type": "group",
  "target_id": "uuid",
  "target_label": "الدعم الفني",
  "before": { "send_permission": "all_members" },
  "after": { "send_permission": "admins_only" },
  "created_at": "..."
}
```

`action` values, all already logged: `forum.published`, `forum.updated`, `forum.archived`, `forum.restored`, `forum.admins_updated`, `forum.members_updated`, `group.created`, `group.updated`, `group.archived`, `group.members_updated`, `group.send_settings_updated`, `announcement.published`, `announcement.deleted`, `report.resolved`. `action_label` is already localized — use it for the cell, `action` for the filter value.

### 4.10 Employee picker

`GET /employees?search=` → `{ "id", "name", "email", "job_title", "branch_name", "avatar_url" }`. Used by every member/admin picker.

---

## 5. Screens → API

| Screen | API |
|--------|-----|
| إدارة المنتديات | `GET /forums?scope=manage` (`FORUM_LIST`) |
| إنشاء منتدى | `POST /forums` (`FORUM_CREATE`) |
| نظرة عامة | `GET /forums/{id}` (`FORUM_VIEW`) |
| المجموعات | `GET /forums/{id}/groups` |
| بيانات المجموعة | `POST /forums/{id}/groups`, `POST .../groups/{groupId}` |
| أعضاء المجموعة | `GET/PUT .../groups/{groupId}/members` |
| صلاحيات المحادثة | `PUT .../groups/{groupId}/send-settings` |
| الأدمنز | `GET/PUT /forums/{id}/admins` |
| الأعضاء | `GET/PUT /forums/{id}/members`, `PUT .../members/{userId}/groups` |
| الإعلانات | `GET /forums/{id}/announcements` |
| إنشاء/تعديل إعلان | `POST /forums/{id}/announcements[/{id}]` |
| البلاغات | `GET /forums/{id}/reports`, `POST .../reports/{reportId}/resolve` |
| الإعدادات | `POST /forums/{id}`, `/archive`, `/restore` |
| سجل النشاط | `GET /forums/{id}/activity` |

---

## 6. Status, empty, and error states

| Situation | UI |
|-----------|----|
| List `result_count = 0` | Empty state inside the table, keep KPI cards and the create button |
| `403` | Not this user's forum/permission. Send them back to `/forums` |
| `422` | Show `errors` under the matching field. On the create wizard, jump to the step owning the first error |
| `404` on a group/announcement | It was deleted. Return to its list |
| Archive | Confirm first, then refetch the forum so the status chip flips to مؤرشف |
| Save draft | Toast, stay on the list; the new row shows مسودة |

Chat is not a dashboard screen — members read and send from the mobile app only.

---

## 7. Backend setup notes (for DevOps)

Same module as mobile: `modules/Forum`, migrations already run. No Reverb/FCM configuration needed for the dashboard — this guide's endpoints are plain REST. See `docs/FORUM_MOBILE_DEVELOPER_GUIDE.md` §9 for the real-time/push setup the mobile side needs.
