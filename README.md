# Pathology Lab Software
# Make it In Pakistan / Kashmir

Pathology Lab Software is a comprehensive, open-source solution designed to streamline the operations of pathology laboratories. This software is crafted with the needs of laboratories in mind, providing tools for efficient management of patient records, test results, billing, and reporting. Developed in the vibrant region of Pakistan/Kashmir, this project embodies the spirit of local innovation and expertise.

## Features

- **Patient Management**: Easily store and manage patient information, including demographics, medical history, and test orders.
- **Test Result Tracking**: Automated recording and tracking of laboratory test results, with support for a wide range of diagnostic tests.
- **Report Generation**: Generate detailed, customizable reports for patients and physicians, with options for email or printed delivery.
- **Billing and Invoicing**: Simplified billing process with integrated invoicing and payment tracking, ensuring seamless financial operations.
- **Inventory Management**: Keep track of lab supplies and equipment, with automated alerts for restocking to avoid disruptions in service.
- **User-Friendly Interface**: Intuitive design with role-based access for different user types, such as administrators, lab technicians, and doctors.
- **Data Security**: Advanced encryption and data protection measures to ensure patient confidentiality and comply with healthcare regulations.
- **Analytics and Insights**: Gain insights into lab performance and trends with built-in analytics and reporting tools.

## Why "Make in Pakistan/Kashmir"?

This project is proudly developed in Pakistan/Kashmir, harnessing local talent and resources to create a solution tailored for the unique challenges faced by laboratories in the region. By choosing Pathology Lab Software, you support the growth of local tech ecosystems and contribute to the empowerment of skilled developers and entrepreneurs.

## Community and Contribution

We believe in the power of community-driven development. Contributions are welcome from developers worldwide, and we encourage collaboration to enhance the software further. Whether you want to report a bug, suggest a new feature, or submit code improvements, your input is valued and appreciated.

## Get Started

To get started with Pathology Lab Software, please visit our [GitHub repository](https://github.com/alimarchal/Pathology-Lab-Software) for installation instructions, documentation, and support. Join us in revolutionizing the pathology lab industry with innovative technology made in Pakistan/Kashmir.

## Local development and demo data

Requires PostgreSQL (18/19). Copy `.env.example` to `.env`, then:

```bash
php artisan key:generate
php artisan migrate:fresh --seed      # seeds permissions + (local/testing only) the "Demo Lab"
```

Demo login (local/testing only, `DemoSeeder` refuses to run elsewhere):

| Email | Password | Role |
| --- | --- | --- |
| `owner@demo-lab.test` | `demo-password-123` | Owner of "Demo Lab" (main branch, default roles, standard test catalog) |

Tenancy is fail-closed: queries on tenant tables return nothing unless a user is signed in, a job/seeder runs inside
`CurrentTenant::runAs()`, or code explicitly opts out with `withoutTenancy()`. Queued jobs use `App\Jobs\Concerns\TenantAware`.
Platform admins (no company) see no tenant data until they enter a company through the audited `ActAsCompany` action.
Production: set `TRUSTED_PROXIES` and follow the checklist at the top of `.env.example`.

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.

## Contact

For any inquiries or feedback, please contact us at [contact@seechangeinnovative.com](mailto:contact@seechangeinnovative.com).

