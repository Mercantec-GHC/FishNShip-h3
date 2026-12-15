ALTER TABLE fish
    ADD COLUMN name_nl VARCHAR(255) NOT NULL DEFAULT '' AFTER name,
    ADD COLUMN name_da VARCHAR(255) NOT NULL DEFAULT '' AFTER name_nl;

UPDATE fish
SET
    name_nl = CASE name
        WHEN 'Salmon' THEN 'Zalm'
        WHEN 'Tuna' THEN 'Tonijn'
        WHEN 'Trout' THEN 'Forel'
        WHEN 'Cod' THEN 'Kabeljauw'
        WHEN 'Swordfish' THEN 'Zwaardvis'
        WHEN 'Mackerel' THEN 'Makreel'
        WHEN 'Herring' THEN 'Haring'
        WHEN 'Catfish' THEN 'Meerval'
        WHEN 'Sardine' THEN 'Sardine'
        ELSE name
    END,
    name_da = CASE name
        WHEN 'Salmon' THEN 'Laks'
        WHEN 'Tuna' THEN 'Tun'
        WHEN 'Trout' THEN 'Ørred'
        WHEN 'Cod' THEN 'Torsk'
        WHEN 'Swordfish' THEN 'Sværdfisk'
        WHEN 'Mackerel' THEN 'Makrel'
        WHEN 'Herring' THEN 'Sild'
        WHEN 'Catfish' THEN 'Malle'
        WHEN 'Sardine' THEN 'Sardin'
        ELSE name
    END;