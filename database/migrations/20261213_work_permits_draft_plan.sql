-- План черновика отделён от неизменяемых записей выдачи и допуска.
ALTER TABLE work_permit_documents ADD COLUMN draft_plan_json JSON DEFAULT NULL AFTER work_description;
