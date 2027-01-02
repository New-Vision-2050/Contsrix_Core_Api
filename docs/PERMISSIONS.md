# Permissions: how they work and how to add one

Read this before you add a route, a page, a button or a permission.

The one rule behind everything here: **being signed in is not a permission.** Every API says who may call it, and one
that says nothing is refused. Hiding a button protects nothing, because anyone can send the request from Postman.

## The pieces

| Piece | Where |
| --- | --- |
| The company's permissions, as `KEY => full name` | `modules/*/Config/permissions.php` |
| Who may call a route, first way | `->permission(Permission::A(), Permission::B())` on the route |
| Who may call a route, second way | a line in the module's `Config/access.php` |
| The words of `access.php`, and the groups | `config/api_access.php` |
| The guard that refuses | `modules/RoleAndPermission/Middleware/EnforceApiAccess.php` |
| What each word means, in code | `modules/RoleAndPermission/Access/` |
| Which company a record belongs to | `config/company_records.php` |
| Names that people read, Arabic and English | `lang/{ar,en}/permission_labels.php` |
| The permissions in the frontend | `lib/permissions/permission-names/index.ts` in `constrix_base` |

A user gets permissions through their role. A role can only hold what its company's package holds: **a permission that
is missing from the package disappears from the role**. Super admins of the central company pass every check.

### A permission counts inside one company

"May see bank accounts" means the bank accounts of the caller's own company. `CompanyRecords` makes sure of that before
any controller runs: it looks at **every** id in the address and in the body, finds the record, and refuses the request
when the record belongs to another company. You write nothing for it in a route, but:

- `config/company_records.php` lists the tables and the columns that lead to their owner. **A new table with a
  `company_id`, a `project_id` or a `user_id` goes there**, and `CompanyRecordsTest` fails until it does. A table with
  numbers for ids also needs the names of its fields or its routes.
- It checks what a request *names*. A list names nothing, so its query has to stay in the company by itself: the model
  needs its tenant scope, and `withoutTenancy()` needs `CompanyRecords::ofCaller($query)` in its place. A table with both
  common rows and rows of one company needs `CompanyRecords::commonOrOwn($query, 'company_id')`, and a list of things
  that are in projects needs `whereIn('project_id', $projectRoleAccess->readable($user, $sections, $keys))`.
  `ListsStayInCompanyTest` asks every list with two companies, and fails when a row of the other one comes back.
  `unseen-lists.php` beside it names the lists that it can't read. A new one there needs a look by hand.
- A record with no owner at all counts as shared by every company.
- The central company works with all of them. Programs that are about all the companies (the companies list, packages)
  are in `central_only` of `config/api_access.php`: their permissions do nothing in any other company.
- A project that another company shared counts as the caller's, and then the project rules decide.

### Names

`main-program.sub-program.action`, where the two programs match the sidebar. When the sub program has more than one
feature, `main-program.sub-program*feature.action`.

    PROJECT_TYPE_CREATE => work-panel.project-settings*project-type.create

Code always uses the key. Tables made in the program settings (employees, clients and brokers) have their permissions in
the database instead, such as `DYNAMIC.employees_LIST`. That is what `section:` is for.

### Projects have their own permissions

Inside a project, the person's **role in the project** decides, not their company role. The names are in
`config('projectmanagement.permissions')` and the check is `ProjectRoleAccess`:

- Someone in the team with a project role can do what that role says, in the tabs of the project. Opening the project
  itself, editing it and its requirements ask for the company's permission.
- Someone outside the team needs the company's permission (`PROJECT_MANAGEMENT_*`), and gets only the sections that are
  open to the company (`ProjectRoleAccess::OPEN_TO_COMPANY`). The rest is for the team.
- The project of a request comes from the route, the fields, or the record that it is about (`AccessRecords`). **A
  request without a project is refused**: its answer would be about all of them. The contract screens name the contract
  instead, with `contract:VIEW`.
- The address and the body can name two different projects. All the projects, files and folders that a request names have
  to fit, wherever they are.
- When a project let the request in, and not a permission of the company, the list has to stay in that project:
  `ApiAccess::limit($query)`, or `ApiAccess::limitPeople($query)` for a list about people.

## What happens to a request

1. Sign-in (`auth:api`), then the company (tenancy), then `->permission()` if the route has it.
2. `EnforceApiAccess` runs last, on every route under `api/`. First the company of what the request names (above). Then a route
   with its own `->permission()` passes, and any other needs a rule in an `access.php` that fits the request. No rule
   means refused.
3. Refused is **HTTP 404** with `"error": "User does not have the right permissions."`, never 401 or 403: the web app
   signs people out on those.

`RoleAndPermissionServiceProvider::closeApiRoutes()` puts the guard on the routes when the app boots, and
`route:cache` keeps it. Nobody has to remember to add it.

An address outside `api/` has no guard, so an API never goes there. `OpenRoutesTest` knows the few that exist.

`API_ACCESS_ENFORCED=false` in the environment switches the `access.php` rules off for an emergency. `->permission()`
keeps working. **When you move a route from `->permission()` to a rule, or add an address, add it to
`always_enforced` or `until_enforced`** in `config/api_access.php`, or the switch opens what was closed before. `ApiAccessRulesTest` compares
with `production-routes.php`. An API that changes something takes exactly the permission that it took in production while the
rules are off, so it goes in `until_enforced`. The company check stays on: it has its own switch, `COMPANY_RECORDS_ENFORCED`.

A check that is off still runs, stops nobody, and writes down who it would have refused (`AccessRefusals`, table
`api_access_refusals`). `php artisan permissions:refusals` counts them, by address and by program: `Mozilla` is a browser,
anything else an app. Read it before switching a check on. Once it is on, the same table says who was really refused.
Code that makes an answer shorter asks `AccessSwitches` first: a check that is off shortens nothing either.

## Which way to use

**`->permission()`** when company permissions are the whole answer. With several, any one of them is enough:

```php
Route::get('/', [OrderController::class, 'index'])
    ->permission(Permission::ECOMMERCE_ORDER_LIST(), Permission::ECOMMERCE_DASHBOARD_VIEW());
```

**`access.php`** when the answer depends on something else: the person's own record, their role in a project, who
approves the request, or a list shared by many screens.

```php
return [
    'GET employee-tasks/{id}' => ['people@task', 'EMPLOYEE_TASK_ADMIN_LIST'],
    'POST employee-tasks' => 'self',
    'GET company-users/employees' => ['group:employees', 'section:employee.LIST', 'section:employee.VIEW'],
];
```

The key is the method and the address, without `api/v1/`. With a list, the first word that fits lets the request in.

| Word | Lets in |
| --- | --- |
| `PERMISSION_KEY` | whoever holds it |
| `group:employees` | whoever holds any permission of the programs listed under that group in `config/api_access.php` |
| `section:client.CREATE` | the permission of the clients table; `section:any.LIST` for all such tables |
| `section:form.LIST` | the permission of the table whose `registration_form_id` the request names |
| `section:role.CREATE` | the permission of the table of the role that the request names (`role_id` or `role`), in the caller's own company |
| `section:user.VIEW` | the permission of a table that the person in the address is in |
| `own:id` | the person whose id is in that route parameter or field. Everyone it names has to be the caller |
| `project:PROJECT_SAFETY.UPDATE` | the person's role in the project that the request names |
| `project:PROJECT_SAFETY.UPDATE@task` | the same, in the project of that record. A record in no project: no |
| `project:PROJECT_ARCHIVE.VIEW@archive` | the same, in the project of the request and of the folder that it names |
| `project:PROJECT_ROLE.VIEW@any` | whoever has this in one project at least. Only for lists that are the same in all of them |
| `contract:VIEW` | the screens of a contract, by `contractual_engagement_key` |
| `people@task` | whoever created it, is assigned to it, or approves a step of it |
| `approver@notification` | whoever is asked to approve a step of it |
| `files` | deleting a file: whoever may edit the section that it is uploaded in, by the map `files` in `config/api_access.php`. A file that is not in the map: no |
| `client-company:client` | whoever may create clients, for a request that makes the company of a new client |
| `self`, `names`, `checked` | everyone who is signed in. See "Open on purpose" |
| `public` | everyone, signed in or not |
| `closed` | super admins only |

### Whoever may change a thing may see it

Where an API or a screen asks for `LIST` or `VIEW`, the permission to update, delete, activate, export or approve the
same feature is enough too, and `VIEW` is enough for `LIST`. Otherwise a role with "update" alone would open a page that
cannot load the row to update. `CREATE` is not included, because adding a record says nothing about the records of
others.

You write nothing for this: `SeesWhatItChanges` in the backend and `enoughFor()` in the frontend's
`lib/permissions/can.ts` do it. They must stay the same, so change both together.

## Lists shared by many screens

Employees, branches, departments, clients, countries: one screen owns the list and many forms pick from it. Someone who
may create a project must be able to choose its manager, even with no permission on the employees screen.

- List the permissions of the forms that really call it (search the frontend for the address), or use a `group:`.
- Branches, managements and departments are one table, `management_hierarchy`, so they share one group, `structure`.
- When the full answer says more than a picker needs (salaries, phone numbers), give the others only the names with
  `BriefUnless`. It takes permissions and any word of `access.php`. In the controller, `BriefUnless::of()` leaves the
  other fields empty, so that a form still finds them:

```php
Route::get('/', [EmployeeController::class, 'index'])
    ->middleware(BriefUnless::holds('section:employee.LIST', Permission::USER_LIST()));

return Json::item(BriefUnless::of($request, $presenter->getData(), ['id', 'name', 'job_title']));
```

- Add the form to `FormListsTest` with the addresses that it loads. That table is written from the forms and not from the
  rules, so it is what notices that a form can't be filled.

## Open on purpose

These words let in everyone who is signed in, so use them only for these reasons:

- **`self`**: every employee can always clock in and out, do work tasks, ask for leave or an advance, and see their own
  requests, whatever their role or their company's package. **Never put a permission on these.** They are safe because
  the code takes the person from the sign-in and not from the request. If a route takes a `user_id`, it is not `self`:
  use `own:user_id` together with a permission. **A `self` route comes with a test that sends another person's id.**
- **`names`**: plain names that say nothing about the company's work, such as countries, banks and the menu.
- **`checked`**: the code behind the route does the check itself, such as who is in a forum group or whose turn it is to
  approve. Open the code and see the check before you write this word.
- **`public`**: signing in, and what the company's public website shows.

Every open route is also in `tests/Feature/Permissions/open-routes.php`, under its reason. Opening another one fails
`OpenRoutesTest` until you add it there, because no other test can tell a mistake from a decision.

Live updates are the same question. They go out with `LiveChannel::for('company.'.$id)`, and `routes/channels.php` says who
may listen. Never send people's names or work on a plain `Channel`.

## How to

### Add a route

1. Add the route with `->permission()`, or a line in the module's `Config/access.php`.
2. Run `php artisan permissions:audit --strict`. It fails on a route with no permission and no rule, and on a rule that
   names something that doesn't exist.
3. Try it as somebody who should not get through: another company's record, a project that they are not in, no project at
   all, one id in the address and another in the body, a list with one foreign id in it.
4. A route with a fixed word must come before one with a parameter: `/clients/export` before `/clients/{id}`.
   Otherwise the second one answers, with its own permission.

### Add a permission

1. Add the key to the module's `Config/permissions.php`, and the name to `lang/ar` and `lang/en`.
2. Write a migration with `PermissionRollout::add(['NEW_KEY' => ['KEY_THAT_COVERED_IT']])`. It gives the new permission
   to every role and package that could do this before, and never to a person: people get permissions from their role.
   Without it nobody has the permission, and people lose a button they used yesterday. See
   `2027_01_01_170100_add_missing_permissions.php`. Somebody who lacks a permission that already existed does not get it.
3. Use it on the route **and** on the button.

To remove one, use `PermissionRollout::remove()`. It writes down who held it, and `permissions:restore` puts it back.

### Add a page, a tab or a button

In `constrix_base`, with the permission that the API behind it asks for:

- A page: `withServerPermissionsPage(Page, [[A, B]])`. A tab: `usePermittedTabs`. A button: `<Can check={[A]}>` or
  `can(A)`.
- `can([A, B])` needs one of them. `can(A, B)` needs all of them.
- Before a request that only part of the page's visitors may send, check `can()`. A refused request shows as an error.
- Run `npm run test:permissions`.

## Checks

| What | Command |
| --- | --- |
| Every route has a permission or a rule that exists | `php artisan permissions:audit --strict` |
| See all rules | `php artisan permissions:audit --routes` |
| The tests | `php artisan test tests/Feature/Permissions` |
| The frontend | `npm run test:permissions` |

What the tests prove:

- `ApiAccessRulesTest`: someone signed in with no permission reaches no route except those open on purpose.
- `SelfServiceTest`: someone with no permission at all still clocks in, does tasks and asks for leave.
- `OpenRoutesTest`: the open routes are the ones in `open-routes.php`, and nothing new is outside `api/`.
- `CompanyRecordsTest`: every table with an owner is known, and a record of another company is refused.
- `ProjectBoundariesTest`: a role in one project opens nothing in the next one.
- `OtherPeopleTest`: a colleague's alerts, requests, papers and activity.
- `FormListsTest`: each permission that opens a form also opens the lists in it.
- `OnePermissionAtATimeTest`: the guard lets a permission through wherever a route lists it. It reads the same rules, so
  it can't tell that a rule is wrong.
- `SeesWhatItChangesTest`: what comes with a permission, and that the keys and the names agree.
- `ApiAccessWordsTest`: own record, project role, approver and files.

## Before it reaches people

- A change that closes something can lock people out. Count first who uses it without the permission, from
  `api_request_logs`, and get the owner's yes before production.
- The mobile app uses the same backend, and its code is not in these repositories. The request log is the only way to see
  what it calls.
- Both repositories are public. Never write in a commit, a pull request, a log or this file that something is open
  somewhere: report it privately.
