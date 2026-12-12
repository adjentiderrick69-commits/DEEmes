-- ============================================================================
-- DEE MESSAGING - Default Seed Data
-- Seeds default verification badges, animated stickers, and platform settings.
-- Does NOT create any hardcoded admin passwords (use install/setup.php).
-- ============================================================================

INSERT INTO app_settings (setting_key, setting_value) VALUES
    ('message_retention_hours', '72'),
    ('last_cleanup_at', ''),
    ('last_cleanup_deleted_count', '0')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT INTO verification_badges (slug, name, tag_label, color_hex, icon_name, description) VALUES
    ('verified', 'Verified Account', 'Verified', '#0A84FF', 'badge-check', 'Authentic verified DEE MESSAGING identity'),
    ('official', 'Official Account', 'Official', '#30D158', 'shield-check', 'Official platform or organization account'),
    ('creator', 'Featured Creator', 'Creator', '#BF5AF2', 'sparkles', 'Recognized content creator on DEE MESSAGING'),
    ('developer', 'Core Developer', 'Dev', '#FF9F0A', 'code', 'Platform engineer or verified developer'),
    ('vip', 'VIP Member', 'VIP', '#FFD60A', 'crown', 'Distinguished VIP community member')
ON DUPLICATE KEY UPDATE name = VALUES(name), tag_label = VALUES(tag_label), color_hex = VALUES(color_hex);

INSERT INTO stickers (pack_name, slug, title, file_path, is_animated, sort_order, is_active) VALUES
    ('DEE Originals', 'dee-wave', 'Hello Wave', 'public/assets/stickers/dee-wave.svg', 1, 1, 1),
    ('DEE Originals', 'dee-heart', 'Heart Pulse', 'public/assets/stickers/dee-heart.svg', 1, 2, 1),
    ('DEE Originals', 'dee-laugh', 'LOL Glow', 'public/assets/stickers/dee-laugh.svg', 1, 3, 1),
    ('DEE Originals', 'dee-fire', 'On Fire', 'public/assets/stickers/dee-fire.svg', 1, 4, 1),
    ('DEE Originals', 'dee-rocket', 'Blast Off', 'public/assets/stickers/dee-rocket.svg', 1, 5, 1),
    ('DEE Originals', 'dee-party', 'Celebrate', 'public/assets/stickers/dee-party.svg', 1, 6, 1),
    ('DEE Originals', 'dee-thumbs', 'Awesome', 'public/assets/stickers/dee-thumbs.svg', 1, 7, 1),
    ('DEE Originals', 'dee-cool', 'Liquid Cool', 'public/assets/stickers/dee-cool.svg', 1, 8, 1),
    ('DEE Originals', 'dee-crown', 'Royalty', 'public/assets/stickers/dee-crown.svg', 1, 9, 1),
    ('DEE Originals', 'dee-sparkles', 'Magic', 'public/assets/stickers/dee-sparkles.svg', 1, 10, 1),
    ('DEE Originals', 'dee-think', 'Thinking', 'public/assets/stickers/dee-think.svg', 1, 11, 1),
    ('DEE Originals', 'dee-clap', 'Applause', 'public/assets/stickers/dee-clap.svg', 1, 12, 1)
ON DUPLICATE KEY UPDATE title = VALUES(title), file_path = VALUES(file_path);
