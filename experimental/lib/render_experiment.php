<?php
/**
 * File: render_experiment.php
 * Description: Shows one experiment's sections (sample, facility, apparatus, DAQ, protocol, data)
 *              as HTML, for the project overview and the published (DOI) project page.
 *
 * @package    StraboSpot Web Site
 * @author     Jason Ash <jasonash@ku.edu>
 * @copyright  2026 StraboSpot
 * @license    https://opensource.org/licenses/MIT MIT License
 * @link       https://strabospot.org
 */

// Helper functions
function h($str) { return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8'); }

function render_labeled_field($label, $value) {
    if (empty($value) && $value !== '0') return;
    echo '<tr><td style="width:200px;font-weight:600;color:#6c757d;vertical-align:top;">' . h($label) . '</td>';
    echo '<td>' . h($value) . '</td></tr>';
}

function render_section_header($title) {
    echo '<div style="background:#dc3545;color:#fff;padding:8px 12px;margin:25px 0 10px 0;border-radius:3px;">';
    echo '<strong>' . strtoupper(h($title)) . '</strong></div>';
}

function render_section_subheader($title) {
    echo '<h4 style="border-bottom:1px solid #4b5563;padding-bottom:4px;margin:15px 0 8px 0;">' . h($title) . '</h4>';
}

/**
 * Render a single experiment's sections (reused for each experiment in the project)
 */
function render_experiment($json_data, $experiment_id, $project_name) {
    $exp = $json_data->experiment ?? null;
    $title = $experiment_id ?: 'Untitled Experiment';
    if ($exp && !empty($exp->title)) $title = $exp->title;

    // Title
    echo '<div style="text-align:center;margin-bottom:1.5em;">';
    echo '<h3>' . h($title) . '</h3>';
    echo '<p style="color:#6c757d;">Project: ' . h($project_name) . '</p>';
    if ($exp && !empty($exp->id)) echo '<p style="color:#6c757d;">ID: ' . h($exp->id) . '</p>';
    if ($exp) {
        $start = $exp->start_date ?? '';
        $end = $exp->end_date ?? '';
        if ($start || $end) {
            $ds = $start;
            if ($end && $end !== $start) $ds .= ' to ' . $end;
            echo '<p style="color:#6c757d;">' . h($ds) . '</p>';
        }
    }
    echo '</div>';

    if ($exp && !empty($exp->description)) echo '<p>' . h($exp->description) . '</p>';

    if ($exp && !empty($exp->features) && is_array($exp->features)) {
        render_section_subheader('Test Features');
        echo '<p>' . h(implode(', ', (array)($exp->features ?? array()))) . '</p>';
    }

    if ($exp && !empty($exp->author)) {
        $author = $exp->author;
        render_section_subheader('Author');
        $a_str = trim(($author->firstname ?? '') . ' ' . ($author->lastname ?? ''));
        if (!empty($author->affiliation)) $a_str .= ' (' . $author->affiliation . ')';
        echo '<p>' . h($a_str) . '</p>';
        if (!empty($author->email)) echo '<p>Email: ' . h($author->email) . '</p>';
    }

    // Sample
    if (!empty($json_data->sample)) {
        $sample = $json_data->sample;
        render_section_header('Sample');
        echo '<table class="myDataTable"><tbody>';
        render_labeled_field('Name', $sample->name ?? '');
        render_labeled_field('ID', $sample->id ?? '');
        render_labeled_field('IGSN', $sample->igsn ?? '');
        render_labeled_field('Description', $sample->description ?? '');
        echo '</tbody></table>';

        if (!empty($sample->material->material)) {
            $mat = $sample->material->material;
            render_section_subheader('Material');
            echo '<table class="myDataTable"><tbody>';
            render_labeled_field('Type', $mat->type ?? '');
            render_labeled_field('Name', $mat->name ?? '');
            render_labeled_field('State', $mat->state ?? '');
            render_labeled_field('Note', $mat->note ?? '');
            echo '</tbody></table>';
        }

        if (!empty($sample->material->composition) && is_array($sample->material->composition)) {
            render_section_subheader('Mineralogy');
            echo '<div class="table-wrapper"><table class="myDataTable">';
            echo '<thead><tr><th>Mineral</th><th>Fraction</th><th>Unit</th><th>Grain Size</th></tr></thead><tbody>';
            foreach ($sample->material->composition as $comp) {
                echo '<tr><td>' . h($comp->mineral ?? '') . '</td>';
                echo '<td>' . h($comp->fraction ?? '') . '</td>';
                echo '<td>' . h($comp->unit ?? '') . '</td>';
                echo '<td>' . h(($comp->grainsize ?? '') . ($comp->grainsize ? ' um' : '')) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
    }

    // Facility & Apparatus
    if (!empty($json_data->facility) || !empty($json_data->apparatus)) {
        render_section_header('Facility & Apparatus');

        if (!empty($json_data->facility)) {
            $fac = $json_data->facility;
            render_section_subheader('Facility');
            echo '<table class="myDataTable"><tbody>';
            render_labeled_field('Name', $fac->name ?? '');
            render_labeled_field('Institute', $fac->institute ?? '');
            render_labeled_field('Department', $fac->department ?? '');
            render_labeled_field('Type', $fac->type ?? '');
            render_labeled_field('Description', $fac->description ?? '');
            echo '</tbody></table>';
        }

        if (!empty($json_data->apparatus)) {
            $app = $json_data->apparatus;
            render_section_subheader('Apparatus');
            echo '<table class="myDataTable"><tbody>';
            render_labeled_field('Name', $app->name ?? '');
            render_labeled_field('Type', $app->type ?? '');
            render_labeled_field('ID', $app->id ?? '');
            render_labeled_field('Location', $app->location ?? '');
            render_labeled_field('Description', $app->description ?? '');
            if (!empty($app->features) && is_array($app->features)) {
                render_labeled_field('Features', implode(', ', (array)($app->features ?? array())));
            }
            echo '</tbody></table>';

            if (!empty($app->parameters) && is_array($app->parameters)) {
                echo '<div class="table-wrapper"><table class="myDataTable">';
                echo '<thead><tr><th>Type</th><th>Min</th><th>Max</th><th>Unit</th><th>Note</th></tr></thead><tbody>';
                foreach ($app->parameters as $param) {
                    echo '<tr><td>' . h($param->type ?? '') . '</td>';
                    echo '<td>' . h($param->min ?? '') . '</td>';
                    echo '<td>' . h($param->max ?? '') . '</td>';
                    echo '<td>' . h($param->unit ?? '') . '</td>';
                    echo '<td>' . h($param->note ?? '') . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
        }
    }

    // DAQ
    if (!empty($json_data->daq)) {
        $daq = $json_data->daq;
        render_section_header('Data Acquisition (DAQ)');
        echo '<table class="myDataTable"><tbody>';
        render_labeled_field('Name', $daq->name ?? '');
        render_labeled_field('Type', $daq->type ?? '');
        render_labeled_field('Location', $daq->location ?? '');
        render_labeled_field('Description', $daq->description ?? '');
        echo '</tbody></table>';

        if (!empty($daq->devices) && is_array($daq->devices)) {
            foreach ($daq->devices as $idx => $device) {
                render_section_subheader('Device ' . ($idx + 1) . ': ' . ($device->name ?? 'Unknown'));
                if (!empty($device->channels) && is_array($device->channels)) {
                    echo '<div class="table-wrapper"><table class="myDataTable">';
                    echo '<thead><tr><th>Ch#</th><th>Type</th><th>Header</th><th>Unit</th><th>Sensor</th></tr></thead><tbody>';
                    foreach ($device->channels as $channel) {
                        $header = $channel->header ?? new stdClass();
                        $header_str = implode(' / ', array_filter([
                            $header->type ?? '', $header->spec_a ?? '', $header->spec_b ?? '', $header->spec_c ?? ''
                        ]));
                        $sensor = $channel->sensor ?? new stdClass();
                        $sensor_str = $sensor->detail ?? $sensor->type ?? '';
                        echo '<tr><td>' . h($channel->number ?? '') . '</td>';
                        echo '<td>' . h($channel->type ?? '') . '</td>';
                        echo '<td>' . h($header_str) . '</td>';
                        echo '<td>' . h($header->unit ?? '') . '</td>';
                        echo '<td>' . h($sensor_str) . '</td></tr>';
                    }
                    echo '</tbody></table></div>';
                }
            }
        }
    }

    // Protocol
    if ($exp && !empty($exp->protocol) && is_array($exp->protocol)) {
        render_section_header('Experimental Protocol');
        foreach ($exp->protocol as $idx => $step) {
            $step_title = 'Step ' . ($idx + 1);
            if (!empty($step->test)) $step_title .= ': ' . $step->test;
            echo '<h4 style="border-bottom:1px solid #4b5563;padding-bottom:4px;margin:15px 0 5px 0;">' . h($step_title) . '</h4>';
            echo '<table class="myDataTable"><tbody>';
            render_labeled_field('Objective', $step->objective ?? '');
            render_labeled_field('Description', $step->description ?? '');
            echo '</tbody></table>';
            if (!empty($step->parameters) && is_array($step->parameters)) {
                echo '<p style="font-weight:600;margin:5px 0;">Parameters:</p><ul>';
                foreach ($step->parameters as $param) {
                    $ps = ($param->control ?? '') . ': ' . ($param->value ?? '') . ' ' . ($param->unit ?? '');
                    if (!empty($param->note)) $ps .= ' - ' . $param->note;
                    echo '<li>' . h($ps) . '</li>';
                }
                echo '</ul>';
            }
        }
    }

    // Data
    if (!empty($json_data->data->datasets) && is_array($json_data->data->datasets)) {
        render_section_header('Data');
        foreach ($json_data->data->datasets as $idx => $dataset) {
            render_section_subheader('Dataset ' . ($idx + 1) . ': ' . ($dataset->data ?? 'Unknown'));
            echo '<table class="myDataTable"><tbody>';
            render_labeled_field('Type', $dataset->type ?? '');
            render_labeled_field('Format', $dataset->format ?? '');
            render_labeled_field('ID', $dataset->id ?? '');
            render_labeled_field('Rating', $dataset->rating ?? '');
            render_labeled_field('Description', $dataset->description ?? '');
            render_labeled_field('File', $dataset->path ?? '');
            echo '</tbody></table>';

            if (!empty($dataset->parameters) && is_array($dataset->parameters)) {
                echo '<div class="table-wrapper"><table class="myDataTable">';
                echo '<thead><tr><th>Parameter</th><th>Value</th><th>Error</th><th>Unit</th><th>Note</th></tr></thead><tbody>';
                foreach ($dataset->parameters as $param) {
                    echo '<tr><td>' . h($param->control ?? '') . '</td>';
                    echo '<td>' . h($param->value ?? '') . '</td>';
                    echo '<td>' . h($param->error ?? '') . '</td>';
                    echo '<td>' . h($param->unit ?? '') . '</td>';
                    echo '<td>' . h($param->note ?? '') . '</td></tr>';
                }
                echo '</tbody></table></div>';
            }
        }
    }
}
