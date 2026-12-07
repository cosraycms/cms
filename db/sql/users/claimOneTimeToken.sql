-- Deleting and returning in one statement lets only one request use a token.
DELETE FROM /*:cms.prefix:*/one_time_tokens
WHERE
	token = :token
	AND created >= now() - interval '5 minutes'
RETURNING usr;
