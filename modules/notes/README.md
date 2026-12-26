# Notes module runtime ownership

Этот каталог использует изолированный runtime; `module.json` объявляет `runtime.mode = isolated`, provider, views/assets и владение данными. Указание о незавершённой миграции из `app/*` относится к историческому этапу, а не к текущему коду 1.3.

[Модульная платформа](../../docs/MODULE_PLATFORM.md) · [Руководство пользователя](../../docs/USER_GUIDE.md) · [Границы БД](../../docs/DB_ARCHITECTURE.md).

Owned runtime surfaces:

- note list/create/edit/delete HTTP routes;
- share/unshare/public share routes;
- attachment upload/download/delete/shared-download routes;
- Notes controllers/services/models/policies;
- Notes views and module assets;
- `notes` private-storage namespace;
- notes schema/migration ownership metadata.

Cross-module dependencies must remain explicit platform/module contracts rather than direct inclusion of another module's internal files. Module-owned views/assets move behind the same isolated runtime boundary rather than remaining globally coupled through `app/views`.
