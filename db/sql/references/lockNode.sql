-- Waits for a save of the node. NO KEY, unlike the lock of a save: a node
-- that is being saved may link to this one, and the save's foreign key
-- check would wait for this lock while the rebuild waits for the save.
SELECT node FROM /*:cms.prefix:*/nodes WHERE node = :key FOR NO KEY UPDATE;
