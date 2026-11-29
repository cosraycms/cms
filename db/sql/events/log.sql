-- A node's events in the order they were recorded.
SELECT
	e.event,
	e.at,
	e.actor,
	coalesce(u.data->>'name', u.username, u.email) AS name,
	e.action,
	e.revision,
	e.data
FROM
	/*:cms.prefix:*/events e
	INNER JOIN /*:cms.prefix:*/users u ON u.usr = e.actor
WHERE
	e.node = :node
ORDER BY
	e.event;
