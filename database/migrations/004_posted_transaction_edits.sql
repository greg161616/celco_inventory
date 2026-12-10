-- Corrected movements retain their place in the original posting sequence.
ALTER TABLE stock_movements ADD COLUMN posting_order BIGINT UNSIGNED NULL;
