const puppeteer = require('puppeteer');
const path = require('path');

const BASE = 'http://localhost/import_order_tracking';
const OUT = path.join(__dirname, 'screenshots');

// Pages: scroll=true means take a 2nd screenshot scrolled down
const pages = [
    { name: 'dashboard',                     url: `${BASE}/dashboard.php?status=active`, scroll: true },
    { name: '01-requisition',               url: `${BASE}/01-requisition.php` },
    { name: '02-purchase-pi-po',            url: `${BASE}/02-purchase-pi-po.php?po_id=33`, scroll: true },
    { name: '2.5-bond-processing',          url: `${BASE}/2.5-bond-processing.php?po_id=33`, scroll: true },
    { name: '03-commercial-bank-submission', url: `${BASE}/03-commercial-bank-submission.php?po_id=33`, scroll: true },
    { name: '04-purchase-buyer-feedback',    url: `${BASE}/04-purchase-buyer-feedback.php?po_id=33` },
    { name: '05-commercial-feedback',        url: `${BASE}/05-commercial-feedback-submission.php?po_id=33` },
    { name: '06-finance-clearing',           url: `${BASE}/06-finance-clearing.php?po_id=33` },
    { name: '07-commercial-transmitted-lc',  url: `${BASE}/07-commercial-transmitted-lc.php?po_id=33` },
    { name: '08-purchase-lc-to-supplier',    url: `${BASE}/08-purchase-lc-to-supplier.php?po_id=33` },
    { name: '09-shipment',                   url: `${BASE}/09-shipment.php?po_id=33`, scroll: true },
    { name: '09-5-finance-amount',           url: `${BASE}/09-5-finance-amount.php` },
    { name: '10-commercial-docs',            url: `${BASE}/10-commercial-docs.php` },
    { name: '10-commercial-endorsed-docs',   url: `${BASE}/10-commercial-endorsed-docs.php` },
    { name: '11-logistics-cnf',              url: `${BASE}/11-logistics-cnf.php` },
    { name: '12-logistics-coordination',     url: `${BASE}/12-logistics-coordination.php` },
    { name: '13-logistics-truck-loading',    url: `${BASE}/13-logistics-truck-loading.php` },
    { name: '14-bond-department',            url: `${BASE}/14-bond-department.php` },
    { name: '15-finance-btma',               url: `${BASE}/15-finance-btma.php` },
    { name: '16-store-receiving',            url: `${BASE}/16-store-receiving.php` },
];

(async () => {
    const browser = await puppeteer.launch({
        headless: 'new',
        args: ['--no-sandbox', '--disable-setuid-sandbox']
    });

    const page = await browser.newPage();
    await page.setViewport({ width: 1500, height: 900 });

    // Login
    console.log('Logging in...');
    await page.goto(`${BASE}/auth/login.php`, { waitUntil: 'networkidle2', timeout: 15000 });
    const emailInput = await page.$('input[type="email"], input[type="text"]:not([type="hidden"])');
    const passInput = await page.$('input[type="password"]');
    const submitBtn = await page.$('button[type="submit"], .btn-login');
    if (emailInput && passInput && submitBtn) {
        await emailInput.type('admin@company.com');
        await passInput.type('password');
        await Promise.all([
            submitBtn.click(),
            page.waitForNavigation({ waitUntil: 'networkidle2', timeout: 10000 }).catch(() => {})
        ]);
    }
    console.log('Login done:', page.url());

    for (const pg of pages) {
        try {
            console.log(`Capturing: ${pg.name}...`);
            await page.goto(pg.url, { waitUntil: 'networkidle2', timeout: 15000 });
            await new Promise(r => setTimeout(r, 500));

            // Screenshot 1: top of page (viewport only)
            await page.screenshot({
                path: path.join(OUT, `${pg.name}.png`),
                fullPage: false
            });
            console.log(`  OK: ${pg.name}.png`);

            // Screenshot 2: scrolled down (for longer pages)
            if (pg.scroll) {
                const bodyHeight = await page.evaluate(() => document.body.scrollHeight);
                if (bodyHeight > 1000) {
                    // Scroll down ~800px to show the rest
                    await page.evaluate(() => window.scrollBy(0, 750));
                    await new Promise(r => setTimeout(r, 300));
                    await page.screenshot({
                        path: path.join(OUT, `${pg.name}-2.png`),
                        fullPage: false
                    });
                    console.log(`  OK: ${pg.name}-2.png`);
                    // Scroll back to top
                    await page.evaluate(() => window.scrollTo(0, 0));
                }
            }
        } catch (err) {
            console.log(`  FAIL: ${pg.name} - ${err.message}`);
        }
    }

    await browser.close();
    console.log('Done!');
})();
