-- Успешная транзакционная операция больше не занимает активную квоту.
ALTER TABLE `automation_operations` MODIFY `state` ENUM('pending','retry','ready','cancelled','failed','completed') NOT NULL DEFAULT 'pending';
