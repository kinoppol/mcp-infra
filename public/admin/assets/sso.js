// ส่งฟอร์มส่งต่อจาก /auth/callback อัตโนมัติ (ไม่ใช้ inline script เพราะ CSP)
document.querySelector('form[data-sso-relay]')?.submit();
