// Shared settings for the end-to-end suites (see tests/e2e/README.md).
const { execSync } = require('child_process');
const path = require('path');
const fs = require('fs');
const OUT = process.env.E2E_OUT || path.join(__dirname, '..', '..', 'work', 'e2e');
fs.mkdirSync(path.join(OUT, 'shots'), { recursive: true });
module.exports = {
  BASE: process.env.E2E_BASE_URL || 'http://localhost:8000',
  SHOTS: path.join(OUT, 'shots'),
  MAIL: process.env.E2E_MAIL_LOG || path.join(OUT, 'mail.log'),
  STORAGE_KEYS: process.env.E2E_STORAGE_KEYS || path.join(OUT, 'storage_keys.txt'),
  OUT,
  sql: q => execSync(`mysql ${process.env.E2E_MYSQL_ARGS || '-uroot'} travelease -N`, { input: q }).toString().trim(),
  passwordHash: () => execSync(`php -r 'echo password_hash("pass1234", PASSWORD_DEFAULT);'`).toString(),
  // Answers the built-in security check ("What is 7 plus 5?") on the current page.
  solveCaptcha: async page => {
    const q = await page.locator('label[for=captcha_answer]').innerText();
    const m = q.match(/(\d+) (plus|minus) (\d+)/);
    await page.fill('#captcha_answer', String(m[2] === 'plus' ? +m[1] + +m[3] : +m[1] - +m[3]));
  },
};
