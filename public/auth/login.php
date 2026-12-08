<?php
// URL เริ่ม SSO ของแอป (ตั้งในหน้าแก้ไขแอปของ RVC-ONE ให้ไทล์ใน Workspace เข้าได้ในคลิกเดียว)
// ส่งต่อไปหน้าจัดการ ?p=sso ซึ่งสร้าง state แล้วพาไป RVC-ONE
header('Cache-Control: no-store');
header('Location: ../admin/index.php?p=sso', true, 302);
