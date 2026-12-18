<?php

/*
| Terms & Conditions shown (and recorded) by the installer.
|
| THIS IS A TEMPLATE. The vendor must replace it with legal text reviewed by a lawyer before shipping to customers.
| Bump `version` whenever the wording changes: the accepted version, its SHA-256, the time, IP and name of the person who accepted
| are stored in the database (install_acceptances) and in storage/app/installed.json.
*/

return [
    'version' => '2027-01-template-1',
    'is_template' => true,
    'title' => 'Pathology Lab ERP: Terms and Conditions of Use',
    'sections' => [
        ['heading' => '1. Licence', 'body' => 'You receive a non-exclusive, non-transferable right to install and use this software for the laboratory (company) named during installation. You may not resell, sub-license or remove copyright notices unless your written agreement with the vendor says so.'],
        ['heading' => '2. Patient data and your responsibility', 'body' => 'This software stores protected health information (patient names, contact details, identity numbers, test results and reports). You, the laboratory, are the data controller and are solely responsible for lawful collection, consent, retention and disclosure of that data under the laws that apply to you. You must: keep the server, database and backups physically and logically secure; use HTTPS; give each person their own login with the minimum permissions they need; remove access when staff leave; keep encrypted, tested backups and keep the APP_KEY safe (encrypted patient fields cannot be read without it); never share patient data through unsecured channels.'],
        ['heading' => '3. Clinical responsibility', 'body' => 'Reference ranges, flags, calculations, catalogue content and any AI-assisted analysis are decision-support only. Every range must be reviewed by a qualified pathologist before use. A qualified professional must verify and approve every result before it is released. The software never replaces clinical judgement and the vendor is not liable for clinical decisions.'],
        ['heading' => '4. Security and access', 'body' => 'You are responsible for the confidentiality of the administrator and owner passwords chosen during installation and for every action taken with them. Report any suspected unauthorised access to the vendor without delay. Delete the installer lock only when you intentionally want to reinstall, and remember a reinstall can destroy data.'],
        ['heading' => '5. Third-party services', 'body' => 'Optional integrations (cloud storage, e-mail, WhatsApp, AI providers) send data to third parties you choose. You must have a lawful basis and contract with each such provider. API keys are stored only in the server configuration file (.env).'],
        ['heading' => '6. Warranty and liability', 'body' => 'The software is provided "as is" without warranty of any kind, to the extent permitted by law. The vendor is not liable for indirect or consequential loss, loss of data, loss of profit or clinical harm arising from use of the software, except where the law forbids excluding that liability.'],
        ['heading' => '7. Updates and support', 'body' => 'Support, updates and service levels are governed by your separate agreement with the vendor. Keep the software updated and apply security fixes promptly.'],
        ['heading' => '8. Governing law', 'body' => 'These terms are governed by the law stated in your agreement with the vendor. If there is no such agreement, the laws of the country where the vendor is established apply.'],
    ],
];
