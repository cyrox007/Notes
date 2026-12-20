-- Состав на момент выдачи; старые записи не дополняются по текущему составу.
ALTER TABLE work_permit_issuances ADD COLUMN issued_crew_json JSON DEFAULT NULL AFTER work_conditions;
