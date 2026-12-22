-- Sample nodes for integration testing
-- Assumes basic-types.sql has been loaded

-- Get the type IDs (these should exist after loading basic-types.sql)
DO $$
DECLARE
    test_home_type BIGINT;
    test_page_type BIGINT;
    test_article_type BIGINT;
    test_block_type BIGINT;
BEGIN
    SELECT type INTO test_home_type FROM cms.types WHERE handle = 'test-home' LIMIT 1;
    SELECT type INTO test_page_type FROM cms.types WHERE handle = 'test-page' LIMIT 1;
    SELECT type INTO test_article_type FROM cms.types WHERE handle = 'test-article' LIMIT 1;
    SELECT type INTO test_block_type FROM cms.types WHERE handle = 'test-block' LIMIT 1;

    -- Test homepage
    INSERT INTO cms.nodes (uid, parent, locked, type, creator, content)
    VALUES (
        'test-homepage',
        NULL,
        false,
        test_home_type,
        1,  -- System user
        jsonb_build_object(
            'title', jsonb_build_object(
                'type', 'Cosray\Field\Text',
                'value', jsonb_build_object(
                    'de', 'Testhomepage',
                    'en', 'Test Homepage'
                )
            ),
            'content', jsonb_build_object(
                'type', 'Cosray\Field\RichText',
                'format', 'cosray-richtext',
                'version', 1,
                'value', jsonb_build_object(
                    'de', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Willkommen auf der Testseite'))
                    ))),
                    'en', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Welcome to the test page'))
                    )))
                )
            )
        )
    )
    ON CONFLICT (uid) DO NOTHING;

    -- Add URL path for homepage
    INSERT INTO cms.url_paths (node, path, locale, creator, editor)
    SELECT
        (SELECT node FROM cms.nodes WHERE uid = 'test-homepage'),
        '/',
        'en',
        1,
        1
    WHERE EXISTS (SELECT 1 FROM cms.nodes WHERE uid = 'test-homepage')
    ON CONFLICT DO NOTHING;

    -- Test article 1 (published)
    INSERT INTO cms.nodes (uid, parent, locked, type, creator, content)
    VALUES (
        'test-article-1',
        NULL,
        false,
        test_article_type,
        1,
        jsonb_build_object(
            'title', jsonb_build_object(
                'type', 'Cosray\Field\Text',
                'value', jsonb_build_object(
                    'de', 'Testartikel 1',
                    'en', 'Test Article 1'
                )
            ),
            'body', jsonb_build_object(
                'type', 'Cosray\Field\RichText',
                'format', 'cosray-richtext',
                'version', 1,
                'value', jsonb_build_object(
                    'de', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Inhalt des ersten Testartikels'))
                    ))),
                    'en', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Content of the first test article'))
                    )))
                )
            )
        )
    )
    ON CONFLICT (uid) DO NOTHING;

    -- Test article 2 (unpublished/draft)
    INSERT INTO cms.nodes (uid, parent, locked, type, creator, content)
    VALUES (
        'test-article-2',
        NULL,
        false,
        test_article_type,
        1,
        jsonb_build_object(
            'title', jsonb_build_object(
                'type', 'Cosray\Field\Text',
                'value', jsonb_build_object(
                    'de', 'Testartikel 2 (Entwurf)',
                    'en', 'Test Article 2 (Draft)'
                )
            ),
            'body', jsonb_build_object(
                'type', 'Cosray\Field\RichText',
                'format', 'cosray-richtext',
                'version', 1,
                'value', jsonb_build_object(
                    'de', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Dies ist ein unveröffentlichter Artikel'))
                    ))),
                    'en', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'This is an unpublished article'))
                    )))
                )
            )
        )
    )
    ON CONFLICT (uid) DO NOTHING;

    -- Test block
    INSERT INTO cms.nodes (uid, parent, locked, type, creator, content)
    VALUES (
        'test-block-1',
        NULL,
        false,
        test_block_type,
        1,
        jsonb_build_object(
            'content', jsonb_build_object(
                'type', 'Cosray\Field\RichText',
                'format', 'cosray-richtext',
                'version', 1,
                'value', jsonb_build_object(
                    'de', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Testblock Inhalt'))
                    ))),
                    'en', jsonb_build_object('type', 'doc', 'content', jsonb_build_array(jsonb_build_object(
                        'type', 'paragraph',
                        'content', jsonb_build_array(jsonb_build_object('type', 'text', 'text', 'Test block content'))
                    )))
                )
            )
        )
    )
    ON CONFLICT (uid) DO NOTHING;

    INSERT INTO cms.publications (node, published, hidden)
    SELECT n.node, v.published, v.hidden FROM cms.nodes n
    JOIN (VALUES ('test-homepage', true, false), ('test-article-1', true, false), ('test-article-2', false, false), ('test-block-1', true, false)) AS v(uid, published, hidden) ON v.uid = n.uid;
END $$;
