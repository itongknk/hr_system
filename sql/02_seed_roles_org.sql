INSERT INTO organizations (code, name, is_active, timezone)
VALUES ('DEFAULT', 'หน่วยงานหลัก (เริ่มต้น)', true, 'Asia/Bangkok')
ON CONFLICT (code) DO NOTHING;
