-- Understanding anchors v3: make 4 normal good service and 5 reachable for clearly attentive/reassuring calls.
-- Idempotent; only our own v_pbx_ci_questionnaires rows.
WITH upd AS (
  SELECT qn.uuid,
         jsonb_agg(
           CASE WHEN q->>'id' = 'understanding' THEN
             q || jsonb_build_object(
               'guidance', '1 = dismissive, rushed or interrupts the customer. 2 = minimal or scripted acknowledgement only, little attention. 3 = polite but passive: brief acknowledgements, does not really engage with the concern. 4 = good service: listens without interrupting, acknowledges the concern and responds helpfully. 5 = strong service: consistently attentive and patient, restates or reflects the concern, reassures the customer and follows through.')
           ELSE q END ORDER BY ord) AS qs
  FROM v_pbx_ci_questionnaires qn,
       LATERAL jsonb_array_elements(qn.definition->'questions') WITH ORDINALITY AS t(q, ord)
  WHERE jsonb_typeof(qn.definition->'questions') = 'array'
    AND EXISTS (SELECT 1 FROM jsonb_array_elements(qn.definition->'questions') e WHERE e->>'id' = 'understanding')
  GROUP BY qn.uuid
)
UPDATE v_pbx_ci_questionnaires qn
SET definition = jsonb_set(qn.definition, '{questions}', upd.qs), update_date = now()
FROM upd WHERE qn.uuid = upd.uuid;
