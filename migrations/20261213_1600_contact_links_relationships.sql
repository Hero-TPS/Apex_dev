-- migrations/20261213_1600_contact_links_relationships.sql
-- Friend / family links between clients.
-- 1. contact_links was first made by hand, before migrations existed, so it is created here if missing (dev, new databases).
-- 2. link_type is widened to hold a relationship label from Services -> System Variables ("Brother / sister", "Friend", ...).
--    Existing links keep their value ('household').
-- 3. linked_from_id: the client whose page the link was made from. link_type is then what the other client is to that one
--    (e.g. from Mary's page: Anna is Mary's "Brother / sister"). NULL for older links, which read the same both ways.
-- Safe to run twice.

CREATE TABLE IF NOT EXISTS contact_links (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    contact_id_a INT NOT NULL,
    contact_id_b INT NOT NULL,
    link_type    VARCHAR(50) NULL DEFAULT 'household',
    created_at   DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_contact_links_pair (contact_id_a, contact_id_b)
);

ALTER TABLE contact_links
    MODIFY COLUMN link_type VARCHAR(50) NULL DEFAULT 'household';

ALTER TABLE contact_links
    ADD COLUMN IF NOT EXISTS linked_from_id INT NULL;
