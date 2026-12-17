-- Existing and newly provisioned accounts complete these fields at sign-in.
ALTER TABLE users
    ADD COLUMN first_name VARCHAR(100) NULL,
    ADD COLUMN middle_name VARCHAR(100) NULL,
    ADD COLUMN last_name VARCHAR(100) NULL,
    ADD COLUMN birthdate DATE NULL,
    ADD COLUMN sex ENUM('Female','Male') NULL;

-- Keep the name used for each action even after a profile correction.
-- Existing rows retain their user IDs and resolve names at display time.
ALTER TABLE stock_documents
    ADD COLUMN created_by_name VARCHAR(302) NULL,
    ADD COLUMN posted_by_name VARCHAR(302) NULL,
    ADD COLUMN approved_by_name VARCHAR(302) NULL;
ALTER TABLE requisitions ADD COLUMN requested_by_name VARCHAR(302) NULL;
ALTER TABLE requisition_approvals ADD COLUMN decided_by_name VARCHAR(302) NULL;
ALTER TABLE stock_counts
    ADD COLUMN counted_by_name VARCHAR(302) NULL,
    ADD COLUMN approved_by_name VARCHAR(302) NULL;
ALTER TABLE audit_logs ADD COLUMN actor_name VARCHAR(302) NULL;
