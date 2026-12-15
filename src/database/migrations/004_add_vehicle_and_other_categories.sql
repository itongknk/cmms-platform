BEGIN;

UPDATE asset_categories
SET name = 'รถยนต์ / ยานพาหนะ', updated_at = NOW()
WHERE organization_id = '11111111-1111-4111-8111-111111111111'
  AND code = 'vehicle';

UPDATE asset_categories
SET name = 'อุปกรณ์อื่น ๆ / ทั่วไป', updated_at = NOW()
WHERE organization_id = '11111111-1111-4111-8111-111111111111'
  AND code = 'other_asset';

COMMIT;