-- Rollback of 2026_09_23 (document_seller_snapshots).
-- Guarded: refuses (SIGNAL 45000) if any row exists — once even one document has been issued or backfilled
-- with a real snapshot, dropping this table would strip that document of its frozen seller details and make
-- its next reprint silently fall back to whatever the live tenant record says (exactly the defect this
-- feature exists to close) — never done automatically.
DELIMITER $$
DROP PROCEDURE IF EXISTS _rb_2026_09_23$$
CREATE PROCEDURE _rb_2026_09_23()
BEGIN
  DECLARE existing_rows INT DEFAULT 0;
  IF (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_seller_snapshots') > 0 THEN
    SELECT COUNT(*) INTO existing_rows FROM document_seller_snapshots;
    IF existing_rows > 0 THEN
      SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'ROLLBACK REFUSED: document_seller_snapshots rows exist; dropping would strip issued documents of their frozen seller details';
    END IF;
    DROP TABLE document_seller_snapshots;
  END IF;
END$$
DELIMITER ;
CALL _rb_2026_09_23();
DROP PROCEDURE _rb_2026_09_23;
