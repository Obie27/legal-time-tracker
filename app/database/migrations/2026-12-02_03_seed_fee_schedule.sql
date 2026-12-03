INSERT INTO fee_schedule (id, default_hourly, per_page, words_per_page, short_limit_minutes, flat_fee, max_revision_rounds, vat_rate, rounding)
VALUES (1, 1750.00, 185.00, 450, 15, 2000.00, 2, 0.1500, 'up');
INSERT INTO fee_activity (activity_key, label, basis, active, sort) VALUES
 ('complex_drafting', 'Complex drafting / redline', 'hourly', 1, 0),
 ('consultation', 'Consultation / meeting / call', 'hourly', 1, 1),
 ('research', 'Legal research', 'hourly', 1, 2),
 ('short_drafting', 'Short drafting / substantive email', 'short_drafting', 1, 3),
 ('standard_contract', 'Standard contract (fixed fee)', 'flat', 1, 4),
 ('non_billable', 'Non-billable / admin', 'non_billable', 1, 5);
INSERT INTO fee_tier (contracts, name, discount, rate, months) VALUES
 (2, 'Essentials Pack', '10%', 1800.00, 3),
 (4, 'Startup / Launch Pack', '15%', 1700.00, 6),
 (6, 'Scale-Up Pack', '20%', 1600.00, 9),
 (10, 'Enterprise Suite', '25%', 1500.00, 12);
