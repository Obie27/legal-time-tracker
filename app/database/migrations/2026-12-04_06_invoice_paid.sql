-- When an invoice was paid (set by hand in the Billing tab). NULL = not paid yet. Used by the debtor ageing report.
ALTER TABLE invoice ADD COLUMN paid_at DATETIME NULL;
