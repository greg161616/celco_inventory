ALTER TABLE stock_documents
    ADD COLUMN issued_by_employee_id BIGINT UNSIGNED NULL,
    ADD COLUMN approved_by_employee_id BIGINT UNSIGNED NULL,
    ADD COLUMN checked_by_employee_id BIGINT UNSIGNED NULL,
    ADD CONSTRAINT fk_issue_issuer_employee FOREIGN KEY (issued_by_employee_id) REFERENCES employees(id),
    ADD CONSTRAINT fk_issue_approver_employee FOREIGN KEY (approved_by_employee_id) REFERENCES employees(id),
    ADD CONSTRAINT fk_issue_checker_employee FOREIGN KEY (checked_by_employee_id) REFERENCES employees(id);
