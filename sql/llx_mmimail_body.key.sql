-- Index plein texte des corps (RM4273) : la recherche par mots-clés relisait
-- tous les corps à chaque requête. Prévu « après la reprise de l'historique »
-- (RM3336), jamais créé jusque-là.
ALTER TABLE llx_mmimail_body ADD FULLTEXT INDEX ft_mmimail_body_text (body_text);
