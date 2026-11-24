-- ROLLBACK for M11 (2026_10_07_ask_sadms_assistant.sql) — only AFTER the pre-P22 backend is back.
-- The pre-P22 code never reads these tables, so leaving them in place is harmless and is the recommended rollback.
-- They hold only assistant conversations/preferences/usage — no business record lives here. Check first:
SELECT COUNT(*) AS conversations FROM assistant_conversations;
SELECT COUNT(*) AS usage_rows FROM assistant_usage;
-- Only if you want the assistant's own history gone as well:
-- DROP TABLE assistant_messages; DROP TABLE assistant_conversations; DROP TABLE assistant_usage; DROP TABLE assistant_preferences;
