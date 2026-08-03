const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer');

function readEnvFile(filePath) {
  if (!fs.existsSync(filePath)) {
    return {};
  }

  const env = {};
  const lines = fs.readFileSync(filePath, 'utf8').split(/\r?\n/);
  for (const rawLine of lines) {
    const line = rawLine.trim();
    if (!line || line.startsWith('#')) {
      continue;
    }

    const eq = line.indexOf('=');
    if (eq === -1) {
      continue;
    }

    const key = line.slice(0, eq).trim();
    const value = line.slice(eq + 1).trim();
    env[key] = value;
  }

  return env;
}

function parseArgs(argv) {
  const args = {};

  for (let i = 0; i < argv.length; i += 1) {
    const arg = argv[i];
    if (!arg.startsWith('--')) {
      continue;
    }

    const key = arg.slice(2);
    const next = argv[i + 1];
    if (!next || next.startsWith('--')) {
      args[key] = '1';
      continue;
    }

    args[key] = next;
    i += 1;
  }

  return args;
}

function buildDefaultOutputPath(args) {
  if (args.output) {
    return path.resolve(args.output);
  }

  const today = new Date().toISOString().slice(0, 10);
  return path.resolve('E:/xampp/htdocs/email/data', `import-order-dashboard-${today}.pdf`);
}

async function main() {
  const args = parseArgs(process.argv.slice(2));
  const env = readEnvFile(path.resolve(__dirname, '.env.local'));
  const token = args.token || env.DASHBOARD_EXPORT_TOKEN;

  if (!token) {
    throw new Error('Missing DASHBOARD_EXPORT_TOKEN in .env.local or --token argument.');
  }

  const baseUrl = args.url || 'http://localhost/import_order_tracking/dashboard_export.php';
  const outputPath = buildDefaultOutputPath(args);
  const reqUnit = args['req-unit'] || '';
  const status = args.status || 'active';

  const targetUrl = new URL(baseUrl);
  targetUrl.searchParams.set('download_pdf', '1');
  targetUrl.searchParams.set('page', '1');
  targetUrl.searchParams.set('status', status);
  targetUrl.searchParams.set('token', token);
  if (reqUnit) {
    targetUrl.searchParams.set('req_unit', reqUnit);
  }

  fs.mkdirSync(path.dirname(outputPath), { recursive: true });

  const browser = await puppeteer.launch({
    headless: true,
    args: ['--no-sandbox', '--disable-setuid-sandbox'],
  });

  try {
    const page = await browser.newPage();
    await page.goto(targetUrl.toString(), {
      waitUntil: 'networkidle0',
      timeout: 120000,
    });

    const bodyText = await page.evaluate(() => document.body ? document.body.innerText : '');
    if (bodyText.trim() === 'Forbidden') {
      throw new Error('Dashboard export was rejected. Check DASHBOARD_EXPORT_TOKEN.');
    }

    await page.pdf({
      path: outputPath,
      format: 'A4',
      printBackground: true,
      margin: {
        top: '10mm',
        right: '8mm',
        bottom: '10mm',
        left: '8mm',
      },
    });

    console.log(`PDF saved to ${outputPath}`);
  } finally {
    await browser.close();
  }
}

main().catch((error) => {
  console.error(error.message || error);
  process.exit(1);
});
