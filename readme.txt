=== TechAtelier InfraCheck ===
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.26.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html

Audit your site's public domain and view security and technical SEO reports in the WordPress dashboard.

== Description ==

TechAtelier InfraCheck brings domain audit results into the WordPress admin. It displays technical and SEO scores, findings with correction guides, and a chart of the last ten completed audits. Compare results, filter findings by priority, export CSV files, or print a report to PDF from your browser.

The plugin interface and reports are in French. Remote audits require a TechAtelier account and API credentials. Local Site Health checks cover pending updates, debug logging, and search engine visibility.

== External service ==

This plugin uses [TechAtelier InfraCheck](https://infra.techatelier.fr/) to run domain audits, retrieve reports, and open correction guides and monitoring settings.

* When an administrator connects the site, TechAtelier receives the public domain and the authorization request parameters. WordPress completes the exchange with the service and stores the resulting API key. Administrators can also provide an API key manually.
* When an administrator starts an audit, WordPress sends the public domain and authenticates with the API key over HTTPS. Status and report requests use the scan identifier and API key. Starting an audit uses the account quota.
* Links to guides open the relevant help on TechAtelier. The monitoring link opens TechAtelier with the public domain prefilled. The administrator confirms monitoring there.
* Site Health checks run locally in WordPress and do not contact TechAtelier.

[TechAtelier terms of service](https://techatelier.fr/terms/) and [privacy policy](https://techatelier.fr/privacy/).

== Installation ==

1. Install and activate the plugin from the Plugins screen.
2. Open Tools → TechAtelier InfraCheck → Configuration.
3. Connect the site through TechAtelier or enter an InfraCheck API key with the `scans:write` scope.
4. Open the Rapport tab and select « Analyser mon domaine ».

== Frequently Asked Questions ==

= What happens when I remove the plugin? =

Deactivation retains settings and reports. Uninstalling removes the stored API key, reports, scan history, and pending connection from WordPress, including each site on multisite. You can revoke the corresponding API key in your TechAtelier account.

= Can I test the plugin on localhost without an account? =

Yes. On localhost, private IP addresses and local domain names, open Tools → TechAtelier InfraCheck → Démonstration locale. This view uses fixed fictional data and makes no InfraCheck API requests. No API key, public exposure or audit quota is needed. It exercises report rendering, comparisons, filters, score history and printing. Printed output retains the fictional-data label. CSV exports and remote connection/audit actions are not offered in this view. Real credentials and saved reports are unchanged. Public sites retain the normal workflow.

== Screenshots ==

1. Local demonstration overview with technical and SEO scores. All displayed report data is fictional.
2. Security findings and comparisons in the local demonstration, with priority and new-finding filters.
3. Existing correction-guide links illustrated by fictional HSTS and X-Content-Type-Options findings.
4. Local demonstration score history and chart, based on two fixed fictional reports.
5. Local configuration explaining why remote connection and audits are unavailable. No credential is displayed.

== Changelog ==

= 0.26.3 =
* Improved print pagination to keep table introductions with their first rows while allowing long tables to span pages.
* Added WordPress.org icons, banners and five documented screenshots from the local demonstration.
* Added correction-guide examples to the fictional local reports.
* Added an offline local demonstration with clearly labeled fictional reports.
* Explained why remote connection and audits are unavailable on local WordPress addresses.


= 0.26.2 =
* Declared the plugin license and documented the external service.
* Made the directory readme available in English and addressed Plugin Check findings.
