-- Whether the node is among its own ancestors, deleted ones included. UNION
-- ends the walk at a node it has met, as in a circle that does not hold this
-- node.
WITH RECURSIVE above AS (
	SELECT
		parent
	FROM
		/*:cms.prefix:*/nodes
	WHERE
		node = :node

	UNION

	SELECT
		n.parent
	FROM
		/*:cms.prefix:*/nodes n
		JOIN above a ON n.node = a.parent
)
SELECT
	EXISTS (SELECT FROM above WHERE parent = :node) AS circle;
