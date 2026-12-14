# Panda Pharmacy

B2C and B2B pharmacy storefront for Panda Pharmacy. Academic project built with PHP 8.1, MySQL, PDO, Bootstrap 5, and server-rendered pages. It is a web-based pharmacy e-commerce management system, with medicine inventory management, prescription processing, customer ordering, Paystack payment integration, pharmacist workflows, and administrative reporting.

New orders are priced in Ghana cedis (GHS). Older SSP orders and archived SSP prices stay in the database and are not converted. School-server deployment is documented in `docs/DEPLOYMENT.md`. Do not import `database/seed.sql` or `database/panda_pharmacy_xampp.sql` onto the school server. The steps below are for this XAMPP machine only.

Stage 2 adds registration, login, logout, and role checks. Stage 4 adds the basket, checkout, and order history. Checkout reserves stock immediately. Confirmation does not reserve it a second time. Cancelling or rejecting the order puts that stock back once.

## Local setup (XAMPP)

Tested with PHP 8.2.12 and MariaDB 10.4.32.

1. Start **Apache** and **MySQL** from the XAMPP Control Panel.
2. This project lives at `C:\xampp\htdocs\panda-pharmacy`.
3. Copy configuration if you do not already have one:

   `copy app\config\config.sample.php app\config\config.php`

   The copy in this workspace already matches a default XAMPP MySQL account (`root` with an empty password) and database name `panda_pharmacy`. Change `app/config/config.php` if your MySQL account is different. Set `app.debug` to `false` on any server other people can open.
4. Create the database and import the files. In PowerShell:

```powershell
& 'C:\xampp\mysql\bin\mysql.exe' -u root -e "CREATE DATABASE IF NOT EXISTS panda_pharmacy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
& 'C:\xampp\mysql\bin\mysql.exe' -u root panda_pharmacy -e "source C:/xampp/htdocs/panda-pharmacy/database/schema.sql"
& 'C:\xampp\mysql\bin\mysql.exe' -u root panda_pharmacy -e "source C:/xampp/htdocs/panda-pharmacy/database/seed.sql"
```

   phpMyAdmin alternative: open `http://localhost/phpmyadmin`, create `panda_pharmacy` with collation `utf8mb4_unicode_ci`, select it, then import `database/schema.sql` and `database/seed.sql` in that order.

5. Open the homepage:

   [http://localhost/panda-pharmacy/public/](http://localhost/panda-pharmacy/public/)

   The same page is [http://localhost/panda-pharmacy/public/index.php](http://localhost/panda-pharmacy/public/index.php).

## How to test Stage 1

- The homepage shows the green pharmacy header, hero, categories, featured products, about, contact, and footer.
- Paracetamol is listed as `SSP 3,500.00`.
- Search `paracetamol` from the navigation or the hero. Both the adult tablets and the paediatric suspension should appear. The discontinued cough syrup should not.
- Search `cough`. The page should say no medicines were found.
- Open **Antibiotics**. Azithromycin should show **Unavailable**. Amoxicillin should show **Prescription required**.
- The archived category should not appear.
- Resize the browser, or use a phone-width window. The menu should collapse behind the navigation button.
- Direct requests to application code should be refused, for example `http://localhost/panda-pharmacy/app/config/config.php`.

## How to test Stage 2

Open [http://localhost/panda-pharmacy/public/login.php](http://localhost/panda-pharmacy/public/login.php).

- Register a customer at [http://localhost/panda-pharmacy/public/register.php](http://localhost/panda-pharmacy/public/register.php). The password must be at least 8 characters. A duplicate email is rejected. After success you land on My account, and the password stored in MySQL starts with `$2y$`.
- Register a clinic at [http://localhost/panda-pharmacy/public/clinic/register.php](http://localhost/panda-pharmacy/public/clinic/register.php). The account is saved as pending and you are not signed in.
- Sign in as `clinic.pending@pandapharmacy.local` after setting its password locally. The page says the account is waiting for approval.
- Sign in as `customer@pandapharmacy.local` after setting its password locally. My account shows the customer. Ordering opens. Administration does not: [http://localhost/panda-pharmacy/public/admin/index.php](http://localhost/panda-pharmacy/public/admin/index.php) returns Access denied.
- Sign in as `pharmacist@panda.com` after setting its password locally. Ordering and Administration both return Access denied.
- Sign in as `clinic@pandapharmacy.local` after setting its password locally. Ordering opens and the account shows Juba City Health Centre.
- Sign in as `admin@panda.com` after setting its password locally. Administration lists users and does not show password hashes. Ordering returns Access denied.
- A wrong password stays on the login page. After five wrong attempts from the same browser or address, sign-in is paused for 15 minutes. When that pause ends, the next attempt starts a fresh count of five.
- Log out from the menu. My account then sends you back to the login page.

## How to test Stage 3

The public shop is [http://localhost/panda-pharmacy/public/products.php](http://localhost/panda-pharmacy/public/products.php).

- Search `paracetamol`. Both paracetamol products appear. Search `cough`. The discontinued syrup does not.
- Open a medicine. The page shows the SSP price, stock, and a prescription label when one is required.
- Sign in as `admin@panda.com`, then open [http://localhost/panda-pharmacy/public/admin/products.php](http://localhost/panda-pharmacy/public/admin/products.php).
- Add a category, add a product with a JPG or PNG, and confirm it appears in the shop with the SSP price.
- Deactivate it. The shop and the direct product link no longer show it.
- A customer who opens the product form is denied. A text file renamed as a JPG is rejected.
- Product images are re-saved by PHP GD. This XAMPP install needs `extension=gd` enabled in `C:\xampp\php\php.ini`, then Apache restarted.

## How to test Stage 4

Sign in as `customer@pandapharmacy.local`.

- Open a medicine that is in stock, set a quantity, and choose **Add to basket**. The basket is [http://localhost/panda-pharmacy/public/cart.php](http://localhost/panda-pharmacy/public/cart.php).
- Two packs of Paracetamol at `SSP 3,500.00` show a line total of `SSP 7,000.00`.
- A quantity above the stock on hand is rejected. A quantity of 0 is rejected. **Remove** takes the line off the basket.
- Checkout is [http://localhost/panda-pharmacy/public/checkout.php](http://localhost/panda-pharmacy/public/checkout.php). Collection has no delivery fee. Delivery inside Juba adds `SSP 5,000.00`.
- Place the order. The receipt shows the order number, starting at `0010`. After `9999` the number continues `10000`, `10001`. The receipt also shows the same SSP total, the status, and **Unpaid**. No payment is taken. The catalogue quantity falls by the ordered amount. Submitting the same checkout again opens that saved order instead of creating a second one.
- Your orders are [http://localhost/panda-pharmacy/public/orders.php](http://localhost/panda-pharmacy/public/orders.php). Another customer cannot open that receipt.
- A medicine that needs a prescription is saved as pending prescription review. The receipt accepts the prescription upload. Its stock is reserved too.
- A medicine with no stock cannot be added. In a fresh seed that is Azithromycin. This XAMPP catalogue no longer contains Azithromycin. The pharmacist and administrator accounts are denied at the basket.

## How to test Stage 5

Sign in as `customer@pandapharmacy.local` and place an order that does not need a prescription. The stock falls when the order is saved.

Sign in as `admin@panda.com`.

- Open [http://localhost/panda-pharmacy/public/admin/orders.php](http://localhost/panda-pharmacy/public/admin/orders.php) and confirm the order. A new order already reserved its stock, so confirmation does not reduce it again. An older order that has no reservation movement still has its stock reduced once at confirmation. Confirming again does not reduce it a second time.
- Cancel that order. The same quantity is put back once. A second cancellation does not add it again.
- An order still waiting for a prescription cannot be confirmed. A failed payment cannot be confirmed. A failed or cancelled simulated payment leaves the reserved stock on the order until the order itself is cancelled.
- If the shelf no longer has enough packs, confirmation is refused and nothing is deducted.
- Open [http://localhost/panda-pharmacy/public/admin/stock.php](http://localhost/panda-pharmacy/public/admin/stock.php) and add packs. The movement log shows the restock.
- A customer who opens the admin order list is denied. The customer’s own receipt shows the status updates.

## How to test Stage 6

Sign in as `customer@pandapharmacy.local` and place an order that includes a prescription medicine, such as Amoxicillin. The order stays at pending prescription review and stock does not change.

- On the order receipt, upload a PDF or a JPG, PNG, GIF, or WebP of up to 3 MB. A renamed text file is rejected.
- The file is not stored under the public website. Another customer who opens the download link gets “Prescription not found.”
- Sign in as `pharmacist@panda.com` and open [http://localhost/panda-pharmacy/public/pharmacist/index.php](http://localhost/panda-pharmacy/public/pharmacist/index.php).
- Approve the prescription. The order moves to awaiting payment. Reserved stock stays reserved, and no payment is taken.
- Reject a prescription and enter a reason. The order is closed, reserved stock is returned once, the customer sees the reason, and it cannot be confirmed.
- An order with an unapproved prescription cannot be confirmed by an administrator.

## How to test Stage 7

Pending facilities still cannot sign in. The demonstration pending clinic is `clinic.pending@pandapharmacy.local`.

- Sign in as `admin@panda.com` and open [http://localhost/panda-pharmacy/public/admin/clinics.php](http://localhost/panda-pharmacy/public/admin/clinics.php).
- Approve a pending facility. That account can then sign in. Decline leaves it unable to sign in. Approving the same facility again does not create a second account.
- Sign in as `clinic@pandapharmacy.local` and open [http://localhost/panda-pharmacy/public/clinic/index.php](http://localhost/panda-pharmacy/public/clinic/index.php).
- Start a bulk order from the shop. Checkout is labelled as a bulk order for the facility and requires a note. The saved order is a clinic bulk order, unpaid, and its stock is reserved.
- The facility order history lists that order and its note. A customer who opens the facility page is denied.

## How to test Stage 8

Checkout still saves the order as unpaid. The receipt then shows **PAYMENT SIMULATION — NO REAL MONEY**. No payment is sent to MTN or a bank.

Sign in as `customer@pandapharmacy.local`.

- Place an order and choose mobile money or card. On the receipt, submit a successful simulated payment. The order becomes confirmed, one payment record is stored with an SSP amount and a reference, and stock falls once. Submitting that payment again keeps the same reference and does not reduce stock a second time.
- Submit a failed or cancelled result on another order. Stock stays the same, and an administrator cannot confirm that order.
- Change the posted amount so it no longer matches the order total. The payment is rejected and no record is stored.
- Choose cash on collection or cash on delivery. Recording the cash arrangement does not reserve the stock again. When an administrator confirms the order, the cash record becomes paid. Stock that was reserved at checkout is not deducted a second time.

A prescription that is still waiting for review cannot be paid.

## How to test Stage 9

Sign in as `admin@panda.com`.

- Open [http://localhost/panda-pharmacy/public/admin/index.php](http://localhost/panda-pharmacy/public/admin/index.php). Paid sales are the SSP total of orders marked paid. Confirmed orders are a separate SSP total. Recent orders, low stock, pending prescriptions, and pending clinic approvals are listed.
- Open [http://localhost/panda-pharmacy/public/admin/reports.php](http://localhost/panda-pharmacy/public/admin/reports.php) and filter by date. A range with no orders shows SSP 0.00. A customer who opens either page is denied.
- Open [http://localhost/panda-pharmacy/public/admin/users.php](http://localhost/panda-pharmacy/public/admin/users.php) to suspend or reactivate a customer, clinic, or pharmacist. The signed-in administrator is not changed there, and a clinic that is not approved is sent to the Clinics page.

## How to test Stage 10

This stage prepares the project. It does not put the site on the school server.

- Open the homepage and the shop in a phone-width window. The menu collapses, prices stay in SSP, and the page does not scroll sideways.
- A missing medicine, such as [http://localhost/panda-pharmacy/public/product.php?id=99999](http://localhost/panda-pharmacy/public/product.php?id=99999), says the medicine is not available.
- These addresses are refused: `http://localhost/panda-pharmacy/app/config/config.php`, `http://localhost/panda-pharmacy/database/schema.sql`, and `http://localhost/panda-pharmacy/docs/school-server-requirements.md`.
- The screenshot list is `docs/screenshot-checklist.md`.
- The local database backup is `database/panda_pharmacy_xampp.sql`. Do not import it if you want to keep the current orders. A new empty database uses `database/schema.sql` and then `database/seed.sql`.
- Do not deploy until `docs/school-server-requirements.md` has answers from the school.

The live XAMPP database is no longer a fresh seed. Orders 0010 through 0015 are in it. The demonstration customer is active. The demonstration pending clinic has been approved and can sign in. Order 0012 is a confirmed cash bulk order with its stock already deducted and with no payment row. That row was confirmed before cash settlement was added. Do not invent a payment for it. Re-importing the seed files deletes those orders.

Set `app.debug` to `false` before a demonstration other people can open. The copy in `app/config/config.php` on this machine is `false`. A fresh copy of `config.sample.php` is also `false`. Errors are written to `app/logs/php-error.log`.

## Staff accounts

On this XAMPP database the active administrator is `admin@panda.com` and the active pharmacist is `pharmacist@panda.com`. The older demonstration staff rows stay suspended. A fresh import of `database/seed.sql` creates the emails below with random password hashes. This repository does not contain a password that can sign in.

Set a password for an existing account from the command line. The command reads `PANDA_STAFF_PASSWORD` from the environment for that one run and does not write the password into the project:

```powershell
$env:PANDA_STAFF_PASSWORD = 'choose-a-password-of-at-least-8-characters'
php app/cli/set_staff_password.php admin@panda.com
Remove-Item Env:PANDA_STAFF_PASSWORD
```

The command does not change the account status. A suspended or pending account stays suspended or pending. Keep the password in a password manager. Do not add it to this file, to a SQL file, or to a web page.

| Role | Email | Fresh seed status |
| --- | --- | --- |
| Administrator | admin@panda.com | Active after you set a password |
| Pharmacist | pharmacist@panda.com | Active after you set a password |
| Customer | customer@pandapharmacy.local | Active after you set a password |
| Clinic | clinic@pandapharmacy.local | Active, approved facility, after you set a password |
| Clinic | clinic.pending@pandapharmacy.local | Pending until an administrator approves it |

## Delivery fee

Delivery inside Juba uses one flat fee of **SSP 5,000.00**, stored in the `settings` table as `delivery_fee`. Collection does not use that fee.

## School server

See `docs/school-server-requirements.md`. Do not deploy until those details are known. Hostinger is a possible later host and is not the target of this setup.

## Project layout

- `public/` is the web root (Apache document root on a live server).
- `app/` holds configuration, database access, and later business rules. It is blocked by `.htaccess` under XAMPP.
- `database/` holds `schema.sql`, `seed.sql`, and the local backup `panda_pharmacy_xampp.sql`.
- Prescription files are stored in `app/private_uploads/prescriptions/` and are downloaded only through a checked PHP page.
