# Template Wizard

A three-page wizard application for creating and managing custom data entry templates in StraboSpot.

## Overview

The Template Wizard allows users to either select from existing templates or create new ones by choosing data sections and customizing field layouts through an interactive HandsonTable interface.

## Files

- **index.php** - Landing page: Export / Import / Design cards + My Templates list (js/landing.js)
- **design_template.php** - Column list builder (js/design_template.js, css/template_designer.css); no grid, no data entry

## Usage

### Starting the Wizard

Navigate to: `/TemplateWizard/`

### Page 1: Landing (task first, 2026-09-18)

Three cards lead: **Export a dataset** (export.php), **Import a spreadsheet**
(review.php) and **Design a template** (unfolds the sections picker inline and
POSTs `template_method=new` + `selected_sections[]` to design_template.php).
**My Templates** below lists saved designs with Download blank / Edit / Delete;
Edit is the "use an existing template" path (GET `template_id`).

### Page 2: Template Design (column list builder, 2026-09-18)

Ordered column list (drag handle or arrows, remove, custom headers) beside the
StraboField catalog grouped by section with a filter, and a read-only preview
of the sheet's band + header rows with an example spot. Rules: the id column
is locked first; orientation_type is placed before the first orientation
field automatically (never user-managed). Actions: Save template (ajax.php
save_template, then back to the landing page), Download blank (saves, then
export.php?what=template), Cancel (unsaved-changes prompt). Data entry and
the old paste-to-import path are gone: importing is the Import page's job.
### Export (export.php)

Pick a project, tick one or more datasets, a template and a format. Several
datasets come out in one sheet (Christine Regalla, NAU, 2026-11-24: merging
sample datasets by hand in Excel misaligned columns and lost the dataset
name). Every export carries `strabo_dataset` (each spot's dataset, never
imported), `geometry_type`, `geometry_wkt` and, with orientation columns,
`orientation_role`, blank when unused, so all exports of one template have
the same columns.

### Page 3: Import (review.php)

Upload, target, review, commit. See the PRD; the prototype debug page is gone (2026-09-18).

"Import as new spots" journals each copy's file id (`source_id` in
`field_tabular_runs.rows`). A later upload into the same dataset finds those
copies (`copiesInDataset`): a row whose spot is not itself in the target is
matched to its copy (unchanged or updated), so a merged sheet with rows added
creates only the new rows. A spot copied twice into one dataset is an error;
a copy taken out of the dataset is not matched. Runs before 2026-11-24 have
no source ids.

## Column Mappings

The following sections can be included in templates:

**Spot Data** (always included):
- Name, Date, Self, Notes, Real World Coordinates, Pixel Coordinates, Latitude, Longitude, Altitude

**Orientation Data**:
- Strike, Dip, Planar Feature Type, Other Feature, Rake, Trend, Plunge, Linear Feature Type

**Rock Units**:
- Label, Type, Color

**Sample Data**:
- Sample Type, Sample Size, Sample Color

**Tephra layers** (2026-10-24, for Matt Loewen, AVO):
- All fields of the app's two tephra forms (basic + additional), one row per layer
- Layer Order (layer_order): derived, never stored. Export writes each layer's
  position in the spot's list (1 = first); import sorts the layers by it when
  the column is filled (all of a spot's layers or none, no repeats), else keeps
  the row order
- The layer label (tephra_label) always comes with any tephra column: updates
  match layers by label, so fields outside the template and layer ids survive
- Test: tests/templatewizard/tephra_test.php

## Dependencies

- StraboSpot standard header/footer includes
- Database connection (`db.php`) for future integration

## Data Flow

### Page 1 → Page 2
```json
{
  "template_method": "existing|new",
  "template_id": "123",
  "selected_sections": ["spot", "orientation", "sample"]
}
```

### Page 2 → Page 3
```json
{
  "template_method": "existing|new",
  "template_id": "123",
  "template_name": "My Template",
  "table_data": "[['Name','Date','Strike'],['Sample 1','2025-01-15','45']]"
}
```

## Future Development

- Database integration for saving/loading templates
- User authentication and template ownership
- Template validation and sharing
- Field-level configuration (data types, validation rules)

## Testing

All placeholder data is currently used for testing. Database connections will be implemented in Phase 2.

## Documentation

See `/docs/TemplateWizardPRD.md` for complete product requirements and specifications.
