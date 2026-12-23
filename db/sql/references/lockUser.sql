-- NO KEY, as every write that names its editor holds a key share lock on
-- the user.
SELECT usr FROM /*:cms.prefix:*/users WHERE usr = :key FOR NO KEY UPDATE;
