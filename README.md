# CiviCRM Entity for Drupal 11 and 12

## Installation

This module is installable with normal Drupal composer install steps, `composer require drupal/civicrm_entity`.
    
**Note:**

You should ensure that your `composer.json` file has versioned requirements for both `civicrm/civicrm-core` and `civicrm/civicrm-drupal-8`.

For example:

``` json
       "civicrm/civicrm-core": "^6.16.5",
       "civicrm/civicrm-packages": "^6.16.5",
       "civicrm/civicrm-drupal-8": "^6.16.5",
```

## Optional integrations

Integrations with contributed modules are isolated so CiviCRM Entity can be
installed without loading classes from modules that are not present. Enable an
integration module only when its dependency supports your Drupal core version:

| Feature | Integration module | External dependency |
| --- | --- | --- |
| Views Bulk Operations actions | `civicrm_entity_vbo` | `views_bulk_operations` |
| Rules actions and conditions | `civicrm_entity_rules` | `rules`, `typed_data` |
| Search API datasource | `civicrm_entity_search_api` | `search_api` |
| Field Group bundle support | `civicrm_entity_field_group` | `field_group` |
| Display Suite bundle settings | `civicrm_entity_ds` | `ds` |

The integration modules declare the same core compatibility as CiviCRM Entity
itself, Drupal 11.4 and 12. Whether one can be installed on a given site depends
on its dependency: at the time of writing the published releases of these
contributed modules support Drupal 11 but not yet Drupal 12, so on Drupal 12 an
integration becomes installable when its dependency ships a compatible release.

Integrations are never enabled automatically. When an existing site is updated,
the update report lists any integration whose dependency is already installed so
you can enable the ones you actually want, for example with
`drush en civicrm_entity_rules`.

Fullcalendar View is a test-only integration and is likewise tested only on a
supported Drupal core version.

## CiviCRM Entity Leaflet upgrade to Drupal 10

In the 4.0.x version the civicrm_entity_leaflet module has been removed from the main module repo and put into its own module project http://drupal.org/project/civicrm_entity_leaflet

If upgrading from Drupal 9 to Drupal 10, simply include that module:
`composer require drupal/civicrm_entity_leaflet`

## Version support

8.x-3.x for Drupal 9 Known to work with CiviCRM 5.51+
4.0.x for Drupal 10 Requires CiviCRM 5.60+
5.0.x for Drupal 11.4+ and Drupal 12

We do our best to support as many versions of CiviCRM Core as is feasible. 

CiviCRM Entity is primarily tested and developed with a focus on Extended Support Release (ESR) versions of CiviCRM. Updates needed due to CiviCRM Core are typically driven by reported issues or contributed changes. While it's uncommon for a newer CiviCRM version to encounter issues, for best success use the ESR version.
https://civicrm.org/esr

## API3/API4 compatibility routing

The `api_backend` setting under Advanced settings decides two separate things:
which CiviCRM API runs each operation, and which field names and types Drupal
sees. The first two options keep the existing Drupal entity type IDs and
base-field names, so you can move between them freely:

- `auto` selects API4 or API3 from the checked-in, per-operation compatibility
  matrix before execution.
- `api3` runs everything through the API3 compatibility client. It is what a
  site upgraded from a release before this setting existed runs, and the mode to
  fall back to if an API4 route misbehaves.

New installations are configured with `api4_native`, described below: a new
site has no existing configuration to keep backward compatible, so it starts on
CiviCRM's own field names. Existing sites are different. `civicrm_entity_update_11001()`
pins them to `api3`, and no update hook moves them off it, because renaming base
fields underneath live displays, Views and custom code is an administrator's
decision rather than an upgrade's. A configuration object which has lost the
setting entirely also runs as `api3`, since a missing key means it was written
before the key existed.

An API4 operation is never retried through API3 after execution starts. API3
remains isolated in the compatibility client for entities or domain workflows
which do not yet have equivalent API4 behavior.

The third option is different in kind:

- `api4_native` uses CiviCRM API4 on its own terms, with no API3 compatibility.
  Field names and types come straight from API4 `getFields`, and routing comes
  from live API4 discovery rather than the compatibility matrix.

Changing into or out of `api4_native` changes the site's entity schema. One base
field is renamed -- Contribution's `contribution_source` becomes `source` -- and
the API3-only fields are no longer present: Contribution's `soft_credit_to`,
`note`, `batch_id`, `honor_contact_id`, `payment_processor` and others,
Contact's `current_employer`, Address's `world_region`. API4 fields CiviCRM
Entity has never exposed appear in their place, such as Contact's primary and
billing address, email and phone. Custom fields keep their `custom_N` names,
because API4 spells them `GroupName.FieldName` and a dot cannot be a Drupal
field name. API3 input spellings such as `client_id` and `contribution_test`
are no longer accepted.

Existing field configuration, displays, Views and custom code will need
updating. After switching, run:

```bash
drush civicrm-entity:config-rewrite --from=api3          # report
drush civicrm-entity:config-rewrite --from=api3 --apply  # rewrite
```

It renames what it can and lists what has no API4 counterpart for you to decide
on. Run it after the switch, not before.

Run `drush civicrm-entity:api-audit` after an upgrade or after enabling a
CiviCRM component/extension. The report includes provider availability,
registered Drupal entity types, operation routing, field drift, and configured
fields outside the known API3-era field names. Upgrade-time configuration drift
forces the affected entity to API3 in `auto` without applying a destructive
entity schema update. Run `drush list --filter=civicrm-entity` for the
commands, and `drush help <command>` for each one's options. See the
[test guide](tests/README.md) for running the tests.

### Adding a write adapter

When a record is written through API4, the module first reproduces the API3
behaviour that generic API4 CRUD lacks -- derived dates, name-to-ID resolution,
optimistic locks, action controls -- through a write adapter for the entity.
The module ships one for each entity that needs it under `src/Api/Write`. A
module that exposes a CiviCRM extension's entity can add its own: implement
`Drupal\civicrm_entity\Api\Write\Api4WriteAdapterInterface` (or extend
`Api4WriteAdapterBase`), return the API3 entity name from `getEntity()`, and
declare the service with the tag `civicrm_entity.api4_write_adapter`, or with
`autoconfigure: true`, which applies the tag for you. One adapter per entity:
a second adapter for the same entity is an error.

## Issues

For bug reports, support requests, or feature requests please create an issue in the Drupal.org issue queue https://www.drupal.org/project/issues/civicrm_entity


## Contribution

Primary development happens in the github repo: https://github.com/eileenmcnaughton/civicrm_entity

Please make Drupal 11 and 12 compatibility changes against the 5.0.x branch.

We do plan on shifting primary development to the drupal.org Gitlab infrastructure in time.


### Develop with the most recent version versions.

To get CiviCRM Entity github repo installed with composer the following steps will work:
    
1. Add the CiviCRM Entity repository to your composer.json:  
    `composer config repositories.civicrm_entity vcs https://github.com/eileenmcnaughton/civicrm_entity`
2. Require CiviCRM Entity's `5.0.x` git branch:
    `composer require drupal/civicrm_entity:dev-5.0.x`

## Get support now

CiviCRM Entity is open source software. Its support and improvement depends upon the good will and contribution of open source developers' time and the investment of money by individuals and organizations.

We do our best to answer requests and fix bugs, and are committed to continuing development and supporting the module as both Drupal Core and CiviCRM evolve.

Primary development is managed by [Skvare](https://skvare.com), but a community of developers supports and contributes to the module.

If you or your organization has specific or immediate needs, or simply wishes to support the continued development and maintenance of CiviCRM Entity you can [Contact Skvare](https://skvare.com/contact) and our dedicated team of account managers, business analysts, project managers, and developers will work to get the solution you need, as fast as we can.

## Developers

[Mark Hanna](https://www.drupal.org/u/markusa), Architect and Senior Developer at Skvare, module maintainer.

[Arnold French](https://www.drupal.org/u/dsdeiz), Developer at Skvare

[Eileen Mcnaughton](https://github.com/eileenmcnaughton) Original creator of CiviCRM Entity, and tireless contributor to CiviCRM core and a multitude of CiviCRM Extensions

[Matt Glaman](https://www.drupal.org/u/mglaman) Initial development of the Drupal 8 version was a massive contribution.

[Jitendra Purohit](https://www.drupal.org/u/jitendrapurohit) Developer and contributor

See all contributors: https://github.com/eileenmcnaughton/civicrm_entity/graphs/contributors

## Supporting Organizations

[Skvare](https://skvare.com) Skvare Supporting and managing CiviCRM since 2008. [Every Skvare team member](https://skvare.com/about) has a hand in CiviCRM Entity's continued development.

[Fuzion](https://www.drupal.org/fuzion) Founding organization of the initial versions of CiviCRM Entity, and steady support and contribution throughout the years.

[SemperIT](https://semper-it.com/) Sponsors contribution from D8 onwards

[CiviCRM Core Team](https://civicrm.org/about/core-team) For creating CiviCRM, and supporting us all and Drupal integration in general.

[MyDropWizard](https://www.drupal.org/mydropwizard) Original funding for the Drupal 8 version, and the composerization of CiviCRM
