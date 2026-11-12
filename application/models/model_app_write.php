<?php

use Google\Service\DiscoveryEngine\GoogleCloudDiscoveryengineV1AnswerQueryRequestRelatedQuestionsSpec;
use Vimeo\Vimeo;
use Huncwot\UhoFramework\_uho_fx;
use Huncwot\UhoFramework\_uho_thumb;

require_once('model_app.php');

/**
 * Model for write object action
 */

class model_app_write extends model_app
{
	private $logs_model, $logs_id;
	private $translate = [
		'en' =>
		[
			'unique_field' => 'Object with this value already exists',
		],
		'pl' =>
		[
			'unique_field' => 'Pole o tej wartości (%value%) już istnieje',
		]
	];

	/**
	 * Handles data update or sorting actions for a writeable model record.
	 *
	 * Depending on the request, this method either performs a record update
	 * or a reordering operation (via drag & drop), including plugin hooks.
	 *
	 * @param array|null $params URL or router data (typically includes the model and record ID)
	 * @return void (Outputs JSON and exits)
	 */
	public function getContentData($params = null): void
	{

		// Load language-specific translations
		$this->translate = $this->translate[$this->lang];

		// Parse model and ID from URL
		$page = explode('/', $params['url']);
		$modelParams = explode(',', $page[1]);
		$page_with_params = $page[1];

		$model = $modelParams[0];
		unset($modelParams[0]); // Remove model from param list

		$id = $page[2];

		// For logging purposes
		$this->logs_model = $model;
		$this->logs_id = $id;

		// --- Authorization check ---
		if (!$this->checkAuth($model, [2, 3])) {
			exit('auth::error::[model_app_write]');
		}

		// --- CSRF token check (unless explicitly bypassed) ---
		if (empty($_POST['update_payload_only'])) {
			if (!$this->csrf_token_verify($_POST['_srdcsrftkn'] ?? '')) {
				exit(json_encode(['result' => false]));
			}
		}

		// --- Handle sorting request ---
		if ($id === 'sort') {
			$schema = $this->getSchema($model, true, ['nested' => $modelParams]);

			$result = $this->sortPage($schema, $_POST['field'], explode(',', $_POST['order']));
			$this->cacheKill();
			$this->logsAdd('sort');

			// Post-sort plugin hooks
			$afterHooks = _uho_fx::array_filter($schema['cms']['buttons_page'] ?? [], 'on_update', 1);

			if ($afterHooks) {
				require_once("model_app_plugin.php");

				foreach ($afterHooks as $hook) {
					$plugin = new model_app_plugin($this->sql, $this->lang);
					$plugin->setParent($this);
					$plugin->setCfgPath($this->cfg_path);

					$pluginParams = [
						'page'              => $model,
						'page_with_params' => $page_with_params,
						'params'           => $hook['params'],
						'plugin'           => $hook['plugin'],
						'orm'              => $this->apporm
					];
					$plugin->getContentData(['params' => $pluginParams, 'get' => []]);
				}
			}

			exit(json_encode($result));
		}

		// --- Handle update request ---
		$data = $_POST;

		// Flag: Only return update payload (no actual save)
		if (_uho_fx::getGet('update_payload_only')) {
			$data['update_payload_only'] = true;
		}

		$update_payload_only = isset($data['update_payload_only']);
		if ($update_payload_only) {
			unset($data['update_payload_only']);
		}

		// Handle update_fields (from GET or POST)
		$update_fields = $_POST['update_fields'] ?? [];
		if (_uho_fx::getGet('update_fields')) {
			$update_fields = explode(',', _uho_fx::getGet('update_fields'));
		}

		$update_fields_even_empty = [];


		if (!is_array($update_fields)) {
			$update_fields = [];
		} elseif (!empty($update_fields)) {
			$model_schema = $this->getSchema($model, true, ['nested' => $modelParams]);
			// Expand to language fields like label:lang
			foreach ($update_fields as $k => $v)
				if (str_ends_with($v, ':lang')) {
					foreach ($model_schema['cms']['langs'] as $lang) {
						$vv = str_replace(':lang', $lang['lang_add'], $v);
						$update_fields[] = $vv;
						$update_fields_even_empty[] = $vv;
					}
					unset($update_fields[$k]);
				}

			$update_fields = array_values($update_fields);


			// Pre-fill data for auto-fields
			$existing = $this->apporm->get($model, ['id' => $id], true, null, null, ['additionalParams' => $modelParams]);
			$data = array_merge($existing, $data);
		}
//$update_fields_even_empty=true;


		// Perform update
		$result = $this->updateRecord(
			$model,
			$id,
			$data,
			$modelParams,
			$update_payload_only,
			$update_fields,
			$update_fields_even_empty
		);

		// Clear cache and return result
		$this->cacheKill();

		exit(json_encode($result));
	}

	/**
	 * Performs record update/create action
	 * @param string $model;
	 * @param int $id
	 * @param array $data
	 * @param array $params
	 * @param boolean $update_payload_only
	 * @param array $update_fields
	 * @return array
	 */

	private function updateRecord($model, $id, $data, $params, $update_payload_only, $update_fields, $update_fields_even_empty = [])
	{

		$page_with_params = $model;
		if ($params) $page_with_params = $model . ',' . implode(',', $params);
		$errors = [];

		// transform values from Form fields to model fields
		$d = [];
		foreach ($data as $k => $v) {
			if (substr($k, 0, 2) == 'e_') $d[substr($k, 2)] = $v;
			else $d[$k] = $v;
		}


		$data_payload = $data = $data_depp = $d;

		// schema update

		$schema = $this->getSchema($model, true, ['nested' => $params]);
		$schema = $this->getSchemaDepreceated($schema);

		if ($schema['schema_update']) {
			$schema = $this->updateSchemaSources($schema);
			foreach ($schema['fields'] as $k => $v)
				if (isset($v['options']) && $d[$v['field']]) {
					$exists = _uho_fx::array_filter($v['options'], 'value', $d[$v['field']], ['first' => true]);
					if ($exists && $exists['values']) {
						$data_deep[$v['field']] = $exists['values'];
					}
				}

			if (!is_array($schema['schema_update']))
				$schema['schema_update'] = ['file' => $schema['schema_update']];

			if ($data_deep)
				$schema['schema_update']['file'] = $this->getTwigFromHtml($schema['schema_update']['file'], $data_deep);

			$schema = $this->getSchema($model, true, ['nested' => $params], ['model' => $schema['schema_update']['file']]);
		}

		// update values by sources, for pattern fills etc.
		$data_deep = $this->apporm->updateRecordSources($schema, $data);

		$old_value = $this->apporm->get($schema, ['id' => $id], true);

		// $update_fields --> add UID if image exists
		if ($update_fields)
			foreach ($update_fields as $k => $v) {
				$f = _uho_fx::array_filter($schema['fields'], 'field', $v, ['first' => true]);
				if ($f && $f['type'] == 'image' && !in_array('uid', $update_fields)) $update_fields[] = 'uid';
				if ($f && $f['type'] == 'image' && !empty($f['settings']['sizes']) && !in_array($f['settings']['sizes'], $update_fields)) $update_fields_even_empty[] = $update_fields[] = $f['settings']['sizes'];
			}

		// value updates
		foreach ($schema['fields'] as $k => $v)
			if (!$update_payload_only || isset($data[$v['field']])) {
				if (
					$v['type'] != 'file'
					&& !empty($v['cms']['auto'])
					&& (empty($v['cms']['auto']['on_null']) || !$data[$v['field']])
				) {
					$data_payload[$v['field']] = $data[$v['field']] = $this->updateAutoValue($v, $schema, $data_deep, $params);
				}

				switch ($v['type']) {

					case "float":

						break;

					case "variable":
						$data[$v['field']] = $this->getAutoVariable($v['variable']);
						break;

					case "elements":

						if ($data[$v['field']]) {
							if (is_array($data[$v['field']])) {
								$vv = [];
								foreach ($data[$v['field']] as $k5 => $v5)
									$vv[] = $v5['id'];
							} else $vv = explode(',', $data[$v['field']]);
						} else $vv = [];

						/*
					$iDigits = 8;
					if ($v['output'] == '4digits') $iDigits = 4;
					if ($v['output'] == '6digits') $iDigits = 6;
					if ($v['output'] == 'string') $iDigits = 0;
					*/

						// extract new
						if (isset($data[$v['field'] . '_new'])) $new = json_decode($data[$v['field'] . '_new'], true);
						else $new = null;
						if ($new)
							foreach ($vv as $k2 => $v2)
								if (substr($v2, 0, 4) == 'new_' && $new[$v2]) {
									$add = [$v['settings']['add'] => $new[$v2]];

									$this->apporm->post($v['source']['model'], $add);
									$vv[$k2] = $this->apporm->getInsertId();
									if (!$vv[$k2]) unset($vv[$k2]);
								}

						foreach ($vv as $k2 => $v2)
							if ($vv) {
								//if ($iDigits > 0) $vv[$k2] = _uho_fx::dozeruj($v2, $iDigits);
							} else unset($vv[$k2]);

						$data[$v['field']] = $vv; // implode(',', $vv);


						break;

					case "boolean":

						if ($data[$v['field']] == 'off') $data[$v['field']] = 0;
						elseif ($data[$v['field']] == 'on') $data[$v['field']] = 1;

						break;

					case "timestamp":


						if (isset($v['settings']['on_update']) && $v['settings']['on_update']) {
							unset($data[$v['field']]);
						}


						break;

					case "checkboxes":

						$iDigits = 8;
						if ($v['settings']['output'] == '4digits') $iDigits = 4;
						if ($v['settings']['output'] == '6digits') $iDigits = 6;
						if ($v['settings']['output'] == 'string') $iDigits = 0;

						$val = [];

						if ($data[$v['field']]) {
							foreach ($data[$v['field']] as $k2 => $v2)
								if ($iDigits && is_numeric($v2))
									$val[] = _uho_fx::dozeruj($v2, $iDigits);
								elseif (!$iDigits && $v2 != 'off') $val[] = $v2;
						}

						$data[$v['field']] = implode(',', $val);

						break;

					case "uid":
						if (in_array($v['field'], $update_fields) && $old_value[$v['field']])
							$data[$v['field']] = $old_value[$v['field']];
						else if (!$data[$v['field']]) $data[$v['field']] = uniqid();
						break;

					case "table":

						if ($update_fields && !in_array($v['field'], $update_fields));
						else {

							$t = [];
							$vv = $data[$v['field']];

							if (is_array($vv))
								foreach ($vv as $k2 => $v2) {
									foreach ($v2 as $k3_row => $col)
										if (is_array($col) && is_numeric($k3_row))	// avoid fake placeholder field
											foreach ($col as $k4_row => $value) {
												if (!$t[$k3_row]) $t[$k3_row] = [];
												$t[$k3_row][$k4_row] = $value;
											}
								}

							$t = array_values($t);

							foreach ($t as $k2 => $v2) {
								$t[$k2] = array_values($v2);
								$on = false;
								foreach ($t[$k2] as $k3 => $v3) {
									$t[$k2][$k3] = trim($v3);
									$on = $on || $t[$k2][$k3];
								}
								if ($k2 == count($t) - 1 && !$on) unset($t[$k2]);
							}

							if (!$v['outside']) $data[$v['field']] = $t;
							else {
								$this->writeOutside($v, $t, $data);
								unset($data[$v['field']]);
							}
						}

						break;
				}
			}




		// payload - remove unwanted fields
		foreach ($schema['fields'] as $k => $v)
			if (
				($v['write'] === false) ||
				($update_payload_only && (
					!isset($data_payload[$v['field']])
					|| ($update_fields && !in_array($v['field'], $update_fields))
				)
				)
			) {
				if (in_array($v['field'], $update_fields_even_empty));
				else {
					unset($schema['fields'][$k]);
					unset($schema['cms']['filters']);
				}
			}


		// unique values
		foreach ($schema['fields'] as $k => $v)
			if (isset($v['settings']['unique']) && $v['settings']['unique']) {
				$exists = $this->apporm->get($model, ['id' => ['operator' => '!=', 'value' => $id], $v['field'] => $data[$v['field']]], true, null, null, ['additionalParams' => $params]);
				if ($exists)
					return ['result' => false, 'message' => $v['cms']['label'] . ' - ' . str_replace('%value%', $data[$v['field']], $this->translate['unique_field'])];
			}

		$backup_record_data = [
			'page' => $schema['table'],
			'model' => $schema['model_name'],
			'record' => $id,
			'field' => ''
		];


		// upload handling etc.
		$additional_post = [];
		$additional_put = [];
		$additional_delete = [];


		foreach ($schema['fields'] as $k => $v) {

			$backup_record_data['field'] = $v['field'];
			switch ($v['type']) {

				case "html":
					if (isset($v['settings']['media'])) {
						$r = $this->htmlMediaUpdate(
							$data[$v['field']],
							$schema['model_name'],
							$v['settings']['media'],
							$v
						);

						$data[$v['field']] = $r['html'];
						$additional_post = array_merge($additional_post, $r['post']);
						$additional_put = array_merge($additional_put, $r['put']);
						$additional_delete = array_merge($additional_delete, $r['delete']);
					}

					break;

				case "blocks":

					$json = json_decode($data[$v['field']], true);

					if ($json) {

						if (!empty($v['settings']['media_model'])) {

							$data_pattern = $data;
							$data_pattern['id'] = $id;

							$r = $this->blocksMediaUpdate(
								$json,
								$schema['model_name'],
								$v['settings']['media_model'],
								isset($v['settings']['media_filters']) ? $this->fillPattern($v['settings']['media_filters'], ['twig' => $data_pattern]) : null,
								$v
							);
							$data[$v['field']] = $r['json'];
							$additional_post = array_merge($additional_post, $r['post']);
							$additional_put = array_merge($additional_put, $r['put']);
							$additional_delete = array_merge($additional_delete, $r['delete']);
						}
					} else {
						// avoid invalid json
						unset($data[$v['field']]);
					}


					break;

				case "image":

					$data_id = $data;
					$data_id['id'] = $id;
					$filename = $data[$v['field']];
					if ($filename && !empty($v['settings']['filename_field'])) {
						$data[$v['settings']['filename_field']] = $filename;
					}

					if (!empty($v['cms']['change_uid_on_upload'])) {
						$data[$v['cms']['change_uid_on_upload']] = uniqid();
					}

					// CMS requested funcions

					// for plugin (refresh), let's set rescale only
					if (in_array($v['field'], $update_fields)) {
						$data[$v['field'] . '_rescale'] = 'on';
						if (!$data['uid']) {
							$data['uid'] = $old_value['uid'];
						}
					}

					// remove
					if ($data[$v['field'] . '_remove'] == 'on')
						$r = $this->imageRemove($v, $data_id, true, $backup_record_data);

					// normalize original
					if ($data[$v['field'] . '_normalize'] == 'on') {
						$r = $this->imageNormalize($v, $data);
						if (!$r['result']) $errors = array_merge($errors, $r['errors']);
					}

					// rotate 
					if ($data[$v['field'] . '_rotate']) {
						$r = $this->imageRotate($v, $data, $data[$v['field'] . '_rotate']);
						if (!$r['result']) $errors = array_merge($errors, $r['errors']);
					}

					// rescale
					if ($data[$v['field'] . '_rescale'] == 'on') {
						$filename = $data[$v['field']];
						if (is_array($filename)) $filename = ''; // refresh plugin only
						$r = $this->imageUpload($v, $data, $filename, true, null, 'image', $backup_record_data);
						if (!$r['result']) $errors = array_merge($errors, $r['errors']);
					}
					// recompress
					elseif ($data[$v['field'] . '_recompress'] == 'on') {
						$r = $this->imageUpload($v, $data, $data[$v['field']], true, ['q' => 95, 'filters' => ['usm'], 'use_native' => true], 'image', $backup_record_data);
						if (!$r['result']) $errors = array_merge($errors, $r['errors']);
					}
					// standard
					elseif ($data[$v['field']]) {
						$r = $this->imageUpload($v, $data, $data[$v['field']], false, null, 'image', $backup_record_data);
						if (!$r['result'] && $r['errors']) $errors = array_merge($errors, $r['errors']);
						elseif ($r['extension'] && isset($v['settings']['extension_field'])) {
							$data[$v['settings']['extension_field']] = $r['extension'];
						}
					}

					// image resize
					foreach ($v['images'] as $k2 => $v2)
						if ($data[$v['field'] . '_crop_data_' . $k2]) {
							$crop = explode(',', $data[$v['field'] . '_crop_data_' . $k2]);
							$r = $this->imageUpload(
								$v,
								$data,
								$filename,
								true,
								['folder' => $v2['folder'], 'crop' => [$v2['folder'] => $crop]],
								'image',
								$backup_record_data
							);
							if (!$r['result']) $errors = array_merge($errors, $r['errors']);
						}

					// image - sizes
					if (!empty($v['settings']['sizes'])) {
						$data[$v['settings']['sizes']] = $this->getImageSizes($v, $data);
					}

					break;

				case "file":

					$source = $data[$v['field']];

					if (!empty($v['cms']['change_uid_on_upload'])) {
						$data[$v['cms']['change_uid_on_upload']] = uniqid();
					}

					if ($source && isset($v['settings']['filename_original']))
						$data[$v['settings']['filename_original']] = pathinfo($source, PATHINFO_FILENAME);

					if (!empty($v['settings']['extension'])) $extension = $v['settings']['extension'];
					else
						if ($data['extension']) $extension = $data['extension'];
					elseif ($source) {
						$extension = strtolower(array_pop(explode('.', $source)));
					} else $extension = '';

					if (!empty($v['settings']['size'])) $size = $v['settings']['size'];
					else $size = '';

					if ($extension && !empty($v['settings']['extension_field']))
						$data[$v['settings']['extension_field']] = $extension;

					if ($data[$v['field'] . '_remove'] == 'on') {
						$r = $this->fileRemove($v, $data, null, true);
					} elseif ($data[$v['field']]) {
						$r = $this->fileUpload($v, $data, $data[$v['field']], $extension);
						if ($size) $data[$size] = $r['size'];
						if (!$r['result']) $errors = array_merge($errors, $r['errors']);
						elseif ($v['cms']['auto']) {
							foreach ($v['cms']['auto'] as $k2 => $v2) {
								$r0 = $this->getFileAuto($v2['type'], $r['file']);
								if (isset($r0['value'])) $data[$v2['field']] = $r0['value'];
							}
						}
					} elseif ($v['cms']['auto']) {
						foreach ($v['cms']['auto'] as $k2 => $v2)
							if ($old_value[$v['field']]['src']) {
								$r0 = $this->getFileAuto($v2['type'], $_SERVER['DOCUMENT_ROOT'] . $old_value[$v['field']]['src']);
								if (isset($r0['value'])) $data[$v2['field']] = $r0['value'];
							}
					}


					break;


				case "video":

					$video_uploaded = false;

					if ($data[$v['field'] . '_remove'] == 'on') {
						$r = $this->fileRemove($v, $data, 'mp4', true);
					} elseif ($data[$v['field']]) {

						$r = $this->fileUpload($v, $data, $data[$v['field']], 'mp4');
						if (!$r['result']) $errors = array_merge($errors, $r['errors']);
						else $video_uploaded = true;
					}

					if ($data[$v['field'] . '_cover'] == 'on' || $video_uploaded) {
						$position = floatval($data[$v['field'] . '_video']);
						$cover_field = !empty($v['settings']['field_cover']) ? $v['settings']['field_cover'] : null;
						if ($cover_field) $cover_field = _uho_fx::array_filter($schema['fields'], 'field', $cover_field, ['first' => true]);
						if ($cover_field) {
							$r = $this->videoCover($v, $cover_field, $data, $position);
						}
					}

					break;

				/*
					elements
				*/

				case "elements":
				case "checkboxes":

					if (is_string($data[$v['field']]))
						$data[$v['field']] = explode(',', $data[$v['field']]);
					if (isset($field['settings']['output']) && $field['settings']['output'] != 'string')
						foreach ($data[$v['field']] as $k2 => $v2)
							$data[$v['field']][$k2] = intval($v2);

					break;

				/*
					media type
				*/

				case "media":

					$field = $v['field'];

					if ($data[$v['field']]['filename'])
						$media = explode(';', $data[$v['field']]['filename']);
					else $media = [];

					foreach ($media as $kk => $vv)
						if ($vv === '') unset($media[$kk]);
					$media = array_values($media);

					$new = [];
					$media_model = $this->getSchema($v['source']['model']);

					$image_field = _uho_fx::array_filter($media_model['fields'], 'field', 'image', ['first' => true]);
					$file_field = _uho_fx::array_filter($media_model['fields'], 'field', 'file', ['first' => true]);
					$audio_field = _uho_fx::array_filter($media_model['fields'], 'field', 'audio', ['first' => true]);
					$video_field = _uho_fx::array_filter($media_model['fields'], 'field', 'video', ['first' => true]);

					foreach ($media as $k2 => $v2)

						if ($v2 && $data[$field . '_filename_' . $v2]) {
							$image_type = $data[$v['field']][$v2]['type'];
							if ($image_type == 'file') $image_field = $file_field;

							if (!$image_field) exit('media::no image/file field found');

							$source = $data[$field . '_filename_' . $v2];
							$extension = strtolower(array_pop(explode('.', $source)));
							$uid = uniqid();

							if ($image_type == 'file') {
								$r = $this->fileUpload($file_field, ['uid' => $uid], $source, null, ['remove' => true]);
								$new[$v2] = [
									'uid' => $uid,
									'filename_original' => $r['filename'],
									'extension' => $extension
								];
								if (isset($image_field['settings']['size']))
									$new[$v2][$image_field['settings']['size']] = $r['size'];
							} else
							if ($image_type == 'audio') {
								$im = $image_field;
								if (@$audio_field['settings']['folder']) $im['settings']['folder'] = $audio_field['settings']['folder'];
								$r = $this->fileUpload($im, ['uid' => $uid], $source);
								$new[$v2] = ['uid' => $uid, 'filename_original' => $r['filename']];
							} else
							if ($image_type == 'video') {
								$im = $image_field;
								if (@$video_field['settings']['folder']) $im['settings']['folder'] = $video_field['settings']['folder'];
								$r = $this->fileUpload($im, ['uid' => $uid], $source);
								$new[$v2] = ['uid' => $uid, 'filename_original' => $r['filename']];
								$this->videoCover($video_field, $image_field, $new[$v2], 0);
							} else
							// image
							{
								$data_media = $data;
								$data_media['uid'] = $uid;
								$r = $this->imageUpload($image_field, $data_media, $source, false, null, $image_type);
								if ($r) {

									$new[$v2] = ['uid' => $uid, 'extension' => $r['extension']];
									$new[$v2]['checksum'] = $r['checksum'];
									$new[$v2]['width'] = $r['width'];
									$new[$v2]['height'] = $r['height'];
									$new[$v2]['images_sizes'] = $r['images_sizes'];
								} else exit('error upload image');
							}
						}

					if (!is_array($data[$v['field']]['order']) && $data[$v['field']]['order'])
						$val = explode(',', $data[$v['field']]['order']);
					else $val = [];

					foreach ($val as $kk => $vv)
						if ($vv === '') unset($val[$kk]);
					$val = array_values($val);

					$add = [];
					$existing = [];
					$cover_uid = '';

					foreach ($val as $k2 => $v2) {
						$new_uid = null;
						if (substr($v2, 0, 3) != 'new')
							$old = $this->apporm->get($v['source']['model'], ['id' => $v2], true);
						else $old = null;

						$cap = [];
						$captions = $data[$v['field']][$v2];
						$label = '';

						if ($captions)
							foreach ($captions as $k3 => $v3)
								if ($k3 == 'youtube') {
									$cap['youtube'] = $data[$v['field']][$v2]['youtube'];
									if ($cap['youtube'] && (!$old || $old['youtube'] != $cap['youtube'])) {
										$yt = $this->getYouTubeData($cap['youtube']);
										if ($yt) {
											if ($yt['title']) $label = $yt['title'];
											if (substr($v2, 0, 3) == 'new' || !$old['uid']) $uid = uniqid();
											else $uid = $old['uid'];
											if (!$image_field) exit('media::no image field found');
											$r = $this->imageUpload($image_field, ['uid' => $uid], $yt['cover']);
											if ($r) $new[$v2] = ['uid' => $uid];
										}
									}
								} elseif ($k3 == 'vimeo') {
									$cap['vimeo'] = $data[$v['field']][$v2]['vimeo'];
									$cap['vimeo'] = str_replace('https://vimeo.com/', '', $cap['vimeo']);

									if ($cap['vimeo'] && (!$old || $old['vimeo'] != $cap['vimeo'])) {
										$yt = $this->getVimeoData($cap['vimeo']);
										if ($yt) {
											if (is_string($yt)) $yt = ['cover' => $yt];
											if ($yt['title']) $label = $yt['title'];
											if (substr($v2, 0, 3) == 'new' || !$old['uid']) $uid = uniqid();
											else $uid = $old['uid'];
											if (!$image_field) exit('media::no image field found');

											$r = $this->imageUpload($image_field, ['uid' => $uid], $yt['cover']);
											if ($r) {
												$new[$v2] = ['uid' => $uid, 'extension' => 'jpg'];
												if ($yt['sources']) $cap['vimeo_sources'] = json_encode($yt['sources']);
											}
										}
									}
								} elseif ($k3 == 'url')
									$cap['url'] = $data[$v['field']][$v2]['url'];
								elseif (is_numeric($k3) && $v['captions'][$k3 - 1])
									$cap[$v['captions'][$k3 - 1]['field']] = $data[$v['field']][$v2][$k3];

						if (isset($cap['label']) && $label) $cap['label'] = $label;
						elseif (isset($cap['caption']) && $label) $cap['caption'] = $label;
						elseif (isset($cap['label_PL']) && $label) $cap['label_PL'] = $label;

						if (substr($v2, 0, 3) == 'new') {
							$element = $data[$v['field']][$v2];
							$add = [
								'model' => $schema['model_name'] . @$v['media']['suffix'],
								'model_id' => $id,
								'model_id_order' => $k2 + 1,
								'uid' => $new[$v2]['uid'],
								'filename_original' => $new[$v2]['filename_original'],
								'extension' => $new[$v2]['extension'],
								'type' => $element['type'],
								'date' => date('Y-m-d H:i:s'),
								'width' => $new[$v2]['width'],
								'height' => $new[$v2]['height'],
								'size' => $new[$v2]['size']
							];

							if (!empty($image_field['settings']['sizes']))
								$add[$image_field['settings']['sizes']] = $new[$v2]['images_sizes'];

							if ($new[$v2]['checksum'] && @$v['checksum'])
								$add[$v['checksum']] = $new[$v2]['checksum'];

							$add = array_merge($add, $cap);

							if (isset($v['source']['filters']))
								$add = array_merge($add, $v['source']['filters']);

							$r = $this->apporm->post($v['source']['model'], $add);
							if (!$r) return (['result' => false, 'message' => 'Last error on POST: ' . $this->apporm->getLastError()]);

							$existing[] = $new_uid = $this->apporm->getInsertId();
							unset($val[$k2]);
							if ($k2 == 0) $cover_uid = $add['uid'];
						} else {
							$val[$k2] = ['id' => $v2, 'model_id_order' => $k2 + 1];
							$val[$k2] = array_merge($val[$k2], $cap);
							$existing[] = $v2;
							if ($k2 == 0) $cover_uid = $old['uid'];
						}
					}

					if ($cover_uid && isset($v['settings']['cover_uid'])) {
						$data[$v['settings']['cover_uid']] = $cover_uid;
					}

					if ($val) {

						$output_filters = [
							'model' => $schema['model_name'] . @$v['media']['suffix'],
							'model_id' => $id
						];

						if (isset($v['source']['filters']))
							$output_filters = array_merge($output_filters, $v['source']['filters']);

						$r = $this->apporm->put(
							$v['source']['model'],
							$val,
							$output_filters,
							true
						);
						if ($r === false) return (['result' => false, 'message' => 'Last error on PUT: ' . $this->apporm->getLastError()]);
						else $r = true;
					}

					$delete_filters = [
						'id' => ['operator' => '!=', 'value' => $existing],
						'model' => $schema['model_name'] . @$v['media']['suffix'],
						'model_id' => $id
					];

					if (!$existing) unset($delete_filters['id']);

					if (isset($v['source']['filters']))
						$delete_filters = array_merge($delete_filters, $v['source']['filters']);


					$this->apporm->delete(
						$v['source']['model'],
						$delete_filters,
						true
					);

					break;
			}
		}

		if ($schema['cms']['filters']) $data = array_merge($schema['cms']['filters'], $data);

		$access_data = $this->getAccessWrite($schema, ['nested' => $params]);

		foreach ($access_data as $k => $v)
			if (empty($data[$k])) $data[$k] = $v;
			elseif (is_array($data[$k]) && is_array($v)) $data[$k] = array_merge($data[$k], $v);
			elseif (is_array($data[$k])) $data[$k][] = $v;
			else $data[$k] = $v;


		/*
			cleaning double values
		*/

		foreach ($schema['fields'] as $k => $v)
			switch ($v['type']) {
				case "checkboxes":
				case "elements":
					if ($data[$v['field']] && is_array($data[$v['field']]))
						$data[$v['field']] = array_values(array_unique($data[$v['field']]));

					break;
			}

		/*
		** run auto-translations for standard fields
		*/

		$translate = [];
		$source_lang = 'en';
		$dest_langs = ['es', 'pl'];

		foreach ($schema['fields'] as $k => $v)

			if (!empty($v['cms']['translate']) && !empty($data[$v['field']])) {

				$f = explode('_', $v['field']);
				$lang = array_pop($f);
				$f = implode('_', $f);
				$dest = [];

				/*
				** determine destination fields for translation
				*/

				foreach ($dest_langs as $dl) {

					$find = _uho_fx::array_filter($schema['fields'], 'field', $f . '_' . strtoupper($dl), ['first' => true]);
					if ($find) {

						switch ($find['type']) {
							case 'blocks':
								$val = $data[$find['field']];								
								$empty = empty($val);
								break;
							case 'table':
								$val = $data[$find['field']];
								if (isset($find['settings']['data'])) {
									foreach ($find['settings']['data'] as $kr => $row) {
										foreach ($row as $kc => $cell)
											if (!empty($cell)) {
												unset($val[$kr][$kc]);
											}
										if (empty($val[$kr])) unset($val[$kr]);
									}
								}
								$empty = true;
								foreach ($val as $row)
									foreach ($row as $cell)
										if (!empty($cell)) $empty = false;
								break;
							default:
								$empty = empty($data[$find['field']]);
						}
						if ($empty) {
							$dest[] = ['language' => $dl, 'field' => $find['field'], 'type' => $v['type'], 'value' => null];
						}
					}
				}


				if ($dest && $lang == strtoupper($source_lang)) {


					switch ($v['type']) {
						case 'table':
							$val = json_encode($data[$v['field']]);
							break;
						case 'blocks':
							//$val = json_encode($data[$v['field']]);
							$val = ($data[$v['field']]);
							break;
						case 'file':
							$val = null;
							break;
						default:
							$val = $data[$v['field']];
					}

					if ($val)
						$translate[] = [
							'type' => $v['type'],
							'source' => ['language' => $source_lang, 'field' => $v['field'], 'value' => $val],
							'destination' => $dest
						];
				}
			}


		if ($translate) {

			$data = $this->translateAI($data, $translate);
		}

		/*
		** adding new record
		*/

		if ($id == 'new') {

			// setting up proper order value

			foreach ($schema['fields'] as $k => $v)
				if ($v['type'] == 'order') {
					if (@$v['default'] == 'first') {
						$query = $this->apporm->getFiltersQueryArray($schema);
						if ($query) $query = ' WHERE ' . implode(' && ', $query);
						$this->queryOut('UPDATE ' . $schema['table'] . ' SET `' . $v['field'] . '`=`' . $v['field'] . '`+1 ' . $query);
						$data[$v['field']] = 1;
					} else {
						$last = $this->apporm->get($schema, $schema['cms']['filters'], true, $v['field'] . ' DESC');
						if ($last) $data[$v['field']] = $last[$v['field']] + 1;
					}
				} elseif (isset($v['default']) && $v['default'] === '%variable%') {
					$data[$v['field']] = $this->getAutoVariable($v['variable']);
				}


			$result = $this->apporm->post($schema, $data);
			if ($result === false) exit('error on POST: ' . $this->apporm->getLastError());


			$id_new = $id = $result;
			if ($data['id']) $id_new = $id = $data['id'];

			$is_new_now = true;
			$result = true;
			$this->logs_id = $id_new;
			$this->logsAdd('add');
		} else

		/*
		** updating  record
		*/ {

			$this->backupAdd($schema['table'], $id);
			$data['id'] = $id;
			$this->logsAdd('edit');
			$schema['fields'] = array_values($schema['fields']);

			$result = $this->apporm->put($schema, $data);
			if ($result === false) $errors[] = 'Error on PUT UPDATE ' . $this->apporm->getLastError();
			else $result = true;
			$is_new_now = false;
		}

		/*
		** run auto-translations for non-standard fields
		*/

		$translate = [];
		$translate_classic = [];
		$source_lang = 'en';
		$dest_langs = ['es', 'pl'];
		$data_new = $this->apporm->get($schema, ['id' => $id], true);

		if ($data_new) {
			foreach ($schema['fields'] as $k => $v) {
				$val = $data_new[$v['field']] ?? null;
				if ($v['type'] == 'file') $val = $val['src'] ?? null;

				if (in_array($v['type'], ['file']) && !empty($v['cms']['translate']) && $val) {

					$f = explode('_', $v['field']);
					$lang = array_pop($f);
					$f = implode('_', $f);
					$dest = [];

					foreach ($dest_langs as $dl) {
						$find = _uho_fx::array_filter($schema['fields'], 'field', $f . '_' . strtoupper($dl), ['first' => true]);
						if ($find && empty($data_new[$find['field']]['src'])) {
							$dest[] = [
								'language' => $dl,
								'field' => $find['field'],
								'type' => $v['type'],
								'value' => null
							];
						}
					}

					if ($dest && $lang == strtoupper($source_lang)) {
						switch ($v['type']) {
							case 'file':
								$src = explode('?', $val)[0];
								$val = file_get_contents($_SERVER['DOCUMENT_ROOT'] . $src);
								break;
							default:
								$val = $data[$v['field']];
						}

						if ($val && $dest)
							if (strlen($val) > 1000)
								$translate_classic[] = [
									'type' => $v['type'],
									'source' => ['language' => $source_lang, 'field' => $v['field'], 'value' => $val],
									'destination' => $dest
								];
							else
								$translate[] = [
									'type' => $v['type'],
									'source' => ['language' => $source_lang, 'field' => $v['field'], 'value' => $val],
									'destination' => $dest
								];
					}
				}
			}

			if ($translate || $translate_classic) {
				$data_new = [];
				foreach ($translate as $t) {
					foreach ($t['destination'] as $d) {
						$data_new[$d['field']] = ['type' => $d['type'], 'value' => $d['value']];
					}
				}

				if ($translate) $data_new = $this->translateAI($data_new, $translate);
				if ($translate_classic) $data_new = $this->translateClassic($data_new, $translate_classic);


				foreach ($data_new as $k => $v)
					if (isset($v)) {
						$field = _uho_fx::array_filter($schema['fields'], 'field', $k, ['first' => true]);

						switch ($field['type']) {
							case 'file':
								//if (empty($field['settings']['filename'])) $field['settings']['filename']='{{uid}}';								
								$filename = $this->getTwigFromHtml($field['settings']['filename'], $data) . '.' . $field['settings']['extension'];
								$filename = $_SERVER['DOCUMENT_ROOT'] . '/' . $this->getTwigFromHtml($field['settings']['folder'], $data) . '/' . $filename;
								$filename = str_replace('//', '/', $filename);
								file_put_contents($filename, $v);

								break;
						}
					}
			}
		}


		if ($additional_post)
			foreach ($additional_post as $k => $v) {

				foreach ($v['value'] as $kk => $vv)
					if (is_string($vv)) $v['value'][$kk] = str_replace('%record_id%', $id, $vv);

				$result = $this->apporm->post($v['model'], $v['value']);
				if ($result === false)
					exit('error on additional POST: ' . $this->apporm->getLastError());
			}

		if ($additional_put)
			foreach ($additional_put as $k => $v)
				$this->apporm->put($v['model'], $v['value'], $v['filter']);

		if ($additional_delete)
			foreach ($additional_delete as $k => $v) {
				foreach ($v['value'] as $kk => $vv)
					if (is_string($vv)) $v['value'][$kk] = str_replace('%record_id%', $id, $vv);
				$this->apporm->delete($v['model'], $v['value'], true);
			}


		/*
		** run auto-plugins		
		*/

		$plugins1 = _uho_fx::array_filter(@$schema['cms']['buttons_edit'], 'on_update', 1);
		if ($is_new_now) $plugins2 = _uho_fx::array_filter(@$schema['cms']['buttons_edit'], 'on_add', 1);
		else $plugins2 = [];

		$plugins = array_merge($plugins1, $plugins2);

		// auto-run plugins for the current records
		if ($plugins && !$update_fields) {
			require_once("model_app_plugin.php");

			$class = new model_app_plugin($this->sql, $lang);
			$class->setParent($this);
			$class->setCfgPath($this->cfg_path);
			$class->apporm = $this->apporm;

			$commands = _uho_fx::array_filter($plugins, 'type', 'commands');
			$plugins = _uho_fx::array_filter($plugins, 'type', 'plugin');

			foreach ($plugins as $k => $v) {
				$p = [
					'page' => $model,
					'page_with_params' => $page_with_params,
					'params' => $v['params'],
					'record' => $id,
					'plugin' => $v['plugin'],
					'orm' => $this->apporm
				];
				$output = $class->getContentData(array('params' => $p, 'get' => []));
			}

			foreach ($commands as $k => $v) {
				foreach ($v['commands'] as $kk => $vv) {
					if ($vv['type'] == 'plugin') {
						$p = [
							'page' => $vv['page'],
							'page_with_params' => null,
							'params' => $v['params'] ?? null,
							'record' => $this->getTwigFromHtml($vv['record'], $data),
							'plugin' => $vv['plugin'],
							'orm' => $this->apporm
						];
						$output = $class->getContentData(array('params' => $p, 'get' => []));
					}
				}
			}

			$data = $this->apporm->get($model, ['id' => $id], true, null, null, ['additionalParams' => $params]);
			$new = [];
			foreach ($schema['fields'] as $k => $v) {
				if (
					$v['cms']['auto'] && (empty($v['cms']['auto']['on_null']) || empty($data[$v['field']]))
				) {
					$auto = $this->updateAutoValue($v, $schema, $data, $params);
					if ($auto) $new[$v['field']] = $auto;
				}
			}
			if ($new) {
				$new['id'] = $id;
				$result = $this->apporm->put($schema, $new, false, false);
				if ($result === false) $errors[] = 'Error on PUT: ' . $this->apporm->getLastError();
				else $result = true;
			}
		}

		if ($errors) return (['result' => false, 'message' => implode('<br>Errors: ', $errors)]);
		elseif (!$result) return (['result' => false, 'message' => 'Last error: ' . $this->apporm->getLastError()]);
		elseif ($id == 'new') return (['result' => true, 'id' => $id_new]);
		else return (['result' => true, 'id' => $id]);
	}


	/**
	 * Performs page sort action
	 * @param array $schema
	 * @param string $field
	 * @param array $data
	 * @return boolean
	 */

	private function sortPage($schema, $field, $data)
	{
		$query = $this->apporm->getFiltersQueryArray($schema);
		if ($query) $query = ' && ' . implode(' && ', $query);

		$data = array_values($data);
		foreach ($data as $k => $v) {
			$q = 'UPDATE ' . $schema['table'] . ' SET `' . $field . '`=' . ($k + 1) . ' WHERE id=' . intval($v) . ' ' . $query;
			echo ($q . chr(13) . chr(10));
			$this->queryOut($q);
		}

		return true;
	}

	/**
	 * Creates auto-variable for use with templates
	 * @param string $variable
	 * @return mixed
	 */

	private function getAutoVariable($variable)
	{
		if ($variable)
			switch ($variable) {
				case "user":
					$value = $this->clients->getClientId();
					break;

				case "timestamp":
					$value = date('Y-m-d H:i:s');
					break;
				default:
					exit('Variable::getAutoVariable::not defined or unknown::' . $variable);
			}
		return $value;
	}

	/**
	 * Generates and updates the value of an auto-generated field.
	 *
	 * Supports dynamic patterns, transliteration, URL-friendly formatting,
	 * and uniqueness enforcement within a model.
	 *
	 * @param array $field   Field configuration (must contain 'auto' key)
	 * @param array $schema  Schema definition of the current model
	 * @param array $data    Data used for pattern substitution and auto generation
	 * @param array $params  (Deprecated) Unused
	 * @return mixed         The computed auto value, or null if no pattern is defined
	 */
	private function updateAutoValue(array $field, array $schema, array $data, array $params)
	{

		// Simple case: direct auto-variable reference
		if (is_string($field['cms']['auto'])) {
			return $this->getAutoVariable($field['cms']['auto']);
		}

		// Pattern-based auto value
		$value = $field['cms']['auto']['pattern'] ?? null;
		if (!$value) {
			return null;
		}

		// Ensure type array is set
		if (!isset($field['cms']['auto']['type'])) {
			$field['cms']['auto']['type'] = isset($field['cms']['auto']['url']) ? ['translit', 'url'] : [];
		}

		// Sanitize input values in $data
		if (in_array($field['cms']['auto'], ['translit', 'url']))
			foreach ($data as $k => $v) {
				if (is_string($v)) {
					$v = str_replace(['&', "'", '"'], ['and', '', ''], $v);
					$data[$k] = $v;
				}
			}

		// Inject CMS user if needed in pattern
		$data['cms_user'] = $this->clients->getClientId();

		// Apply pattern using templating engine (e.g., Twig)
		$value = $this->getTwigFromHtml($value, $data);
		$value = htmlspecialchars_decode($value, ENT_QUOTES);

		// Transliterate value if needed
		if (in_array('translit', $field['cms']['auto']['type'])) {
			$value = _uho_fx::removeLocalChars($value, true);
		}

		// Convert to URL-friendly format if needed
		if (in_array('url', $field['cms']['auto']['type'])) {
			$value = preg_replace('/\s+/', '-', $value);                  // Replace spaces with hyphens
			$value = preg_replace('/[^a-zA-Z0-9\-]/', '', $value);        // Remove non-URL-safe characters
			$value = strtolower(str_replace('_', '-', $value));           // Lowercase and replace underscores
			$value = str_replace(['--', '--'], '-', $value);              // Collapse double hyphens
		}

		// Enforce max length for URL slugs (60 chars max)
		if (in_array('url', $field['cms']['auto']['type']) && strlen($value) > 60) {
			$parts = explode('-', $value);
			while (strlen(implode('-', $parts)) > 60) {
				array_pop($parts);
			}
			$value = _uho_fx::trim(implode('-', $parts), '-');
		}

		// Enforce uniqueness if required
		if (!empty($field['cms']['auto']['unique']) && $value !== '') {
			$i = 0;
			$exists = false;
			$original = $value;

			// Loop until unique value is found
			do {
				$candidate = $original;
				if ($i > 0) {
					$candidate .= '-' . $i;
				}

				$filter = [$field['field'] => $candidate];
				$exists = $this->apporm->get($schema['model_name'], $filter, true);
				$i++;
			} while ($exists);

			$value = $candidate;
		}

		return $value;
	}


	/**
	 * Removes image
	 * @param array $field
	 * @param array $data
	 * @param boolean $backup
	 * @param array $record
	 * @return null
	 */

	private function imageRemove($field, $data, $backup = false, $record = false)
	{		
		$dest = $this->updateImageDest($field, $data,'', isset($this->s3));

		$webp = @$field['settings']['webp'];
		foreach ($dest['images'] as $k => $v) {
			if ($k == 0 && $backup) $this->backup_media_add($v['destination'], $record);
			$this->unlink($v['destination']);
			if ($webp) $this->unlink($this->jpg2webp($v['destination']));
			$this->unlink($v['destination_x2']);
			if ($webp) $this->unlink($this->jpg2webp($v['destination_x2']));
		}
	}

	/**
	 * Normalizes original image
	 * @param array $field
	 * @param array $data
	 * @return array
	 */

	private function imageNormalize(array $field, $data)
	{
		$dest = $this->updateImageDest($field, $data);
		$original = $dest['images'][0]['destination'];
		if ($this->s3) $original = $this->s3->getFilenameWithHost($original);

		$source = imagecreatefromjpeg($original);
		if (!$source) $source = imagecreatefrompng($original);

		if ($source) {
			$this->imagejpeg($source, $original);
			return ['result' => true];
		} else {
			return ['result' => false, 'errors' => ['Cannot create source image']];
		}
	}

	/**
	 * Rotates the image
	 * @param array $field
	 * @param array $data
	 * @param float $angle
	 * @return array
	 */

	private function imageRotate(array $field, $data, $angle)
	{
		$dest = $this->updateImageDest($field, $data);
		$images = [];

		foreach ($dest['images'] as $k => $v) {
			$images[] = $v['destination'];
			if ($v['folder'] != 'original' && !empty($v['destination_x2'])) $images[] = $v['destination_x2'];
		}
		$webp = (!empty($field['settings']['webp']));

		foreach ($images as $k => $v) {
			$original = $v;
			if ($this->s3) $original = $this->s3->getFilenameWithHost($original);

			$source = imagecreatefromjpeg($original);
			if (!$source) $source = imagecreatefrompng($original);

			if ($source) {

				$source = imagerotate($source, $angle, 0);
				$this->imagejpeg($source, $original);
				if ($webp && $k > 0) $this->imagewebp($source, str_replace('.jpg', '.webp', $original));
			} else {
				return ['result' => false, 'errors' => ['Cannot create source image']];
			}
		}
		return ['result' => true];
	}

	/**
	 * Extends PHP unlink function to handle S3
	 * @param string $filename
	 * @return boolean
	 */

	private function unlink($filename)
	{		
		if ($this->s3) return $this->s3->unlink($filename);
		else return @unlink($filename);
	}

	/**
	 * Handles image upload, resizing, and optional S3 synchronization.
	 *
	 * Supports cropping, retina images, webp conversion, and rescaling-only mode.
	 *
	 * @param array       $field         Field definition (must contain folder and image variants)
	 * @param array       $data          Record data (must include UID)
	 * @param string|null $filename      Uploaded filename or remote URL
	 * @param bool        $rescale_only  If true, only rescales an existing image
	 * @param array|null  $params        Optional image processing parameters (e.g., crop, rotate)
	 * @param string      $image_type    Optional image type (e.g., 'panorama', defaults to 'image')
	 * @param array       $record        Optional record data for backup logic
	 * @return array                     Result array with status, paths, sizes, and errors if any
	 */
	private function imageUpload($field, $data, $filename, $rescale_only = false, $params = null, $image_type = 'image', $record = []): array
	{
		if (isset($record['record'])) $data['id'] = $record['record'];
		if (!empty($field['settings']['folder'])) {
			$field['settings']['folder'] = $this->getTwigFromHtml($field['settings']['folder'], $data);
		}

		// --- Handle remote image upload (for S3)
		if ($this->s3 && is_string($filename) && str_starts_with($filename, 'http')) {
			$ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'jpg';
			if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif'], true)) $ext = 'jpg';
			$temp_filename = uniqid() . '.' . $ext;
			copy($filename, $this->upload_path . $temp_filename);
			// check mime
			$finfo = new finfo(FILEINFO_MIME_TYPE);
			$realMime = $finfo->file($this->upload_path . $temp_filename);
			if ($realMime) $realMime = explode('/', $realMime)[0];
			if (!$realMime || $realMime != 'image') {
				unlink($this->upload_path . $temp_filename);
				return ['result' => false, 'errors' => ['Mime type should be image']];
			}

			$filename = $temp_filename;
		}

		$images = [];
		$images_sizes = [];
		$errors = [];
		$source_image_size = null;
		$checksum = '';
		$source_filename = null;
		$source_to_remove = null;

		// Use alternate image variants for other image types
		if ($image_type !== 'image' && !empty($field['images_' . $image_type])) {
			$field['images'] = $field['images_' . $image_type];
		}

		// Prepare destination info
		$dir = rtrim(root_doc, '/') . $field['settings']['folder'] . '/';
		$dest = $this->updateImageDest(
			$field,
			$data,
			$filename
		);
		$field['images'] = $dest['images'];
		$extension = $dest['extension'];

		if (is_array($filename)) {
			return ['result' => false, 'errors' => ['Invalid filename']];
		}

		// If source is a URL or passed in via params
		if (is_string($filename) && str_starts_with($filename, 'http')) {
			$source_filename = $filename;
			$filename = basename($filename);
		} elseif (!empty($params['source'])) {
			$filename = basename($params['source']);
		} elseif (!empty($params['source_base64'])) {
			$source_filename = $this->upload_path . uniqid() . '.jpg';
			$data_base64 = explode(',', $params['source_base64']);
			if (count($data_base64) == 2) {
				file_put_contents($source_filename, base64_decode($data_base64[1]));
				$filename = basename($source_filename);
			} else {
				return ['result' => false, 'errors' => ['Invalid base64 image data']];
			}
		}

		// --- Handle rescale-only mode
		if ($rescale_only) {
			$original = $field['images'][0]['destination'];

			if ($this->s3) {
				$source = $source_to_remove = $this->s3GetTempFilename();
				copy($this->s3->getFilenameWithHost($original), $source);
				$original = $source;
			} elseif ($source_filename) {
				$this->backup_media_copy($source_filename, $original, $record);
			}

			if (!file_exists($original)) {
				$errors[] = "model_app_write::rescale::source file not found::{$original}";
			} else {
				if (!empty($params['rotate'])) {
					$img = imagecreatefromjpeg($original);
					$rotated = imagerotate($img, $params['rotate'], 0);
					$this->imagejpeg($rotated, $original);
				}

				$sizes = @getimagesize($original);
				if ($sizes) //
					$images_sizes['original'] = [$sizes[0], $sizes[1]];

				$checksum = md5_file($original);
				$source_image_size = getimagesize($original);
			}
		}

		// --- Normal image upload mode
		else {
			$source = $source_to_remove = $this->upload_path . $filename;

			if ($source_filename) {
				$this->backup_media_copy($source_filename, $source, $record);
			}

			if (!file_exists($source)) {
				$errors[] = "model_app_write::imageUpload2::[" . $field['field'] . "]::source file not found::{$source}";
			} else {
				$checksum = @md5_file($source);
				$source_image_size = getimagesize($source);
			}
		}

		// --- Process each image size variant
		if (empty($errors)) {

			foreach ($field['images'] as $variant) {
				if (!empty($params['folder']) && $variant['folder'] !== $params['folder']) continue;

				// Destination folder
				$folder = $variant['folder'] ? $dir . $variant['folder'] : $dir;
				$folder = $this->getTwigFromHtml($folder, $data);

				// Ensure folder exists
				if (!$this->folder_exists($folder)) {
					mkdir($folder, 0755, true);
					if (!file_exists($folder)) {
						return ['result' => false, 'errors' => ["Cannot create folder: {$folder}"]];
					}
				}

				$destination = $variant['destination'];
				$destination_retina = $variant['destination_x2'];
				$original = $source ?? $field['images'][0]['destination'];

				// No resize — just copy original
				if (empty($variant['width']) && empty($variant['height']) && !$rescale_only) {
					$this->backup_media_copy($source, $destination, $record);
					if ($this->s3) $source_to_remove = $source;
					continue;
				}
				if (empty($variant['width']) && empty($variant['height']) && $rescale_only) {
					continue;
				}

				// Prepare conversion options
				if ($extension !== 'jpg') $variant['output'] = $extension;
				if (!empty($field['settings']['mask'])) $variant['mask'] = $field['settings']['mask'];
				if (!empty($variant['crop'])) {
					$variant['cut'] = $variant['crop'];
					unset($variant['crop']);
				}
				if ($params) $variant = array_merge($variant, $params);

				$crop = null;
				if (!empty($params['crop'][$variant['id']])) {
					[$x1, $y1, $w, $h] = $params['crop'][$variant['id']];
					$crop = ['x1' => $x1, 'y1' => $y1, 'width' => $w, 'height' => $h];
				}

				// WebP support
				$variant['webp'] = $field['settings']['webp'] ?? false;
				if ($variant['webp']) {
					$webp_destination = $this->jpg2webp($destination);
				}

				// --- Perform image conversion ---
				if ($extension !== 'svg') {
					if ($this->s3) {
						$temp_destination = $this->s3GetTempFilename();
						$r = _uho_thumb::convert($filename, $source, $temp_destination, $variant, true, 1, $crop);
						if ($r['result']) {
							$this->s3->copy($temp_destination, $destination);
							if ($variant['webp'] && !empty($r['webp'])) {
								$this->s3->copy($r['webp'], $webp_destination);
							}
						}
					} else {
						$r = _uho_thumb::convert($filename, $original, $destination, $variant, true, 1, $crop);
					}

					if (empty($r['result'])) {
						$errors = array_merge($errors, $r['errors']);
					}

					// --- Handle retina (@2x) variant ---
					if (!empty($variant['retina'])) {
						$variant['width']  = $variant['width'] ? $variant['width'] * 2 : null;
						$variant['height'] = $variant['height'] ? $variant['height'] * 2 : null;

						if ($this->s3) {
							$temp_destination = $this->s3GetTempFilename();
							$r = _uho_thumb::convert($filename, $source, $temp_destination, $variant, true, 1, $crop);
							if ($r['result']) {
								$this->s3->copy($temp_destination, $destination_retina);
								$webp_dest_x2 = $this->jpg2webp($destination_retina);
								if ($variant['webp'] && !empty($r['webp'])) {
									$this->s3->copy($r['webp'], $webp_dest_x2);
								}
							}
						} else {
							$r = _uho_thumb::convert($filename, $original, $destination_retina, $variant, true, 1, $crop);
						}

						if (empty($r['result'])) {
							$errors = array_merge($errors, $r['errors']);
						}
					}
				}

				// --- Collect successful image paths and sizes ---
				foreach ([$destination => $variant['folder'], $destination_retina => $variant['folder'] . '_x2'] as $path => $key) {
					if ($this->file_exists($path)) {
						$im = $this->s3 ? $this->s3->getFilenameWithHost($path) : str_replace(root_doc, '/', $path);
						$images[] = $im;
						if ($sizes = @getimagesize($im)) {
							$images_sizes[$key] = [$sizes[0], $sizes[1]];
						}
					}
				}
			}
		}

		// Cleanup temp file if needed
		if ($source_to_remove) {
			@unlink($source_to_remove);
		}

		// --- Return result ---
		if (empty($errors)) {
			return [
				'result'        => true,
				'checksum'      => $checksum,
				'extension'     => $extension,
				'images'        => $images,
				'images_sizes'  => $images_sizes,
				'width'         => $source_image_size[0] ?? null,
				'height'        => $source_image_size[1] ?? null,
			];
		} else {
			return [
				'result' => false,
				'errors' => $errors,
			];
		}
	}

	/**
	 * Generates an image cover (thumbnail) from a video file using ffmpeg.
	 *
	 * This function extracts a frame at the specified time position from a video,
	 * saves it as a JPEG image, and uploads it to the destination path configured
	 * in the image field (supports local and S3 storage).
	 *
	 * @param array  $video_field  Field configuration for the video file (e.g. folder, filename)
	 * @param array  $image_field  Field configuration for the generated image (e.g. folder, filename, image variants)
	 * @param array  $data         Data record used for filename and path templating (must include UID)
	 * @param float  $position     Time position (in seconds) from which to extract the image
	 * @return boolean             
	 */
	private function videoCover($video_field, $image_field, $data, $position)
	{
		// Resolve video folder path (local or S3)
		$folder_video = $this->s3
			? $this->s3->getFilenameWithHost($video_field['settings']['folder'])
			: rtrim(root_doc, '/') . $video_field['settings']['folder'];

		// Resolve image folder path
		$folder_image = rtrim(root_doc, '/') . $image_field['settings']['folder'];

		// Apply templating to paths
		$folder_video = $this->getTwigFromHtml($folder_video, $data);
		$folder_image = $this->getTwigFromHtml($folder_image, $data);

		// Build video filename
		if (!empty($video_field['settings']['filename'])) {
			$filename = str_replace('%uid%', $data['uid'], $video_field['settings']['filename']);
			$filename = $this->getTwigFromHtml($filename, $data);
		} else {
			$filename = $data['uid'] . '.mp4';
		}

		// Ensure .mp4 extension
		if (!str_contains($filename, '.')) {
			$filename .= '.mp4';
		}

		$video = $folder_video . '/' . $filename;

		// Build default image filename
		if (!empty($image_field['settings']['filename'])) {
			$image_filename = str_replace('%uid%', $data['uid'], $image_field['settings']['filename'] . '.jpg');
			$image_filename = $this->getTwigFromHtml($image_filename, $data);
		} else {
			$image_filename = $data['uid'] . '.jpg';
		}

		// Fallback to original folder if no image variant defined
		$image = $folder_image . '/original/' . $image_filename;

		// Check for configured image variant (e.g., thumb)
		if (!empty($image_field['images'][0]['filename'])) {
			$image = $folder_image . '/';
			if (!empty($image_field['images'][0]['folder'])) {
				$image .= $image_field['images'][0]['folder'] . '/';
			}
			$image .= $this->getTwigFromHtml($image_field['images'][0]['filename'], $data) . '.jpg';
			$image = $this->fillPattern($image, ['keys' => $data]);
		}

		// Destination file (temporary if using S3)
		$image_dest = $this->s3 ? $this->s3GetTempFilename('jpg') : $image;

		// Create folder if needed (local only)
		if (!$this->s3 && !is_dir(dirname($image_dest))) {
			mkdir(dirname($image_dest), 0755, true);
		}

		// Build ffmpeg command to extract frame
		$cmd = sprintf(
			'-i "%s" -vframes 1 -y -ss %s "%s"',
			$video,
			str_replace(',', '.', $position),
			$image_dest
		);

		// Execute ffmpeg
		$this->ffmpeg($cmd);

		// If thumbnail was created, upload it
		if (file_exists($image_dest)) {
			if ($this->s3) {
				$this->s3->copy($image_dest, $image);
			}
			return $this->imageUpload($image_field, $data, null, true);
		}

		return false;
	}

	/**
	 * Handles a file upload and stores it under a generated destination path.
	 *
	 * This method builds the destination path using the field config and UID,
	 * handles name collisions for original filenames, and copies the file
	 * from the upload path to its final location.
	 *
	 * @param array       $field     Field configuration (e.g. folder, filename pattern)
	 * @param array       $data      Record data (must contain UID)
	 * @param string      $filename  Name of the uploaded file in the temp upload directory
	 * @param string|null $extension Optional extension override; auto-detected if not provided
	 * @param array|null  $params    Optional additional parameters (currently unused)
	 * @return array                 Upload result including: success status, path, size, and filename
	 */
	private function fileUpload($field, $data, $filename, $extension = null, $params = null): array
	{
		$errors = [];

		// Resolve folder and source path
		$folder = rtrim(root_doc, '/') . $field['settings']['folder'] . '/';
		$source = $this->upload_path . $filename;

		// Detect extension from source filename if not provided
		$sourceExtParts = explode('.', $source);
		$source_ext = strtolower(end($sourceExtParts));
		if (!$extension) {
			$extension = $source_ext;
		}

		// --- Generate destination filename ---
		if (!empty($field['settings']['filename'])) {
			$dest_filename = $field['settings']['filename'];

			// Handle original filename collisions (if pattern includes %filename_original%)
			if (str_contains($field['settings']['filename'], '%filename_original%')) {
				$nr = 0;
				$originalFilename = $filename;
				$testPath = str_replace('%filename_original%', $filename, $dest_filename);

				while (file_exists($folder . $testPath)) {
					$nr++;
					$nameParts = explode('.', $originalFilename);
					$nameParts[0] .= '-' . $nr;
					$filename = implode('.', $nameParts);
					$testPath = str_replace('%filename_original%', $filename, $dest_filename);
				}
			}

			// Replace tokens in filename
			$dest_filename = str_replace('%filename_original%', $filename, $dest_filename);
			$dest_filename = str_replace('%uid%', $data['uid'], $dest_filename);
			if ($extension && !str_contains($dest_filename, '.')) {
				$dest_filename .= '.' . $extension;
			}
			$dest_filename = str_replace('%extension%', $extension, $dest_filename);
		} else {
			$dest_filename = $data['uid'] . '.' . $extension;
		}


		// Resolve folder and filename using template logic (if dynamic)
		$folder = $this->getTwigFromHtml($folder, $data);
		$dest_filename = $this->getTwigFromHtml($dest_filename, $data);

		// Final destination path
		$destination = str_replace('//', '/', $folder . '/' . $dest_filename);
		$size = 0;

		// --- Validate and copy ---
		if (!file_exists($source)) {
			$errors[] = "model_app_write::source file not found::{$field['field']}::{$source}";
		}

		if (empty($errors)) {
			// Create destination folder if it doesn't exist
			if (!$this->file_exists($folder)) {
				mkdir($folder, 0755, true);
			}

			$size = filesize($source);

			// Copy uploaded file to final destination
			$this->uploadCopy($source, $destination, true);
			@unlink($source); // Clean up source file

			// Verify success
			if (!$this->file_exists($destination)) {
				$errors[] = "model_app_write::file copy error::{$source} -> {$destination}";
			}
		}

		// --- Return result ---
		if (empty($errors)) {
			return [
				'result'   => true,
				'file'     => $destination,
				'size'     => $size,
				'filename' => $dest_filename
			];
		} else {
			return [
				'result' => false,
				'errors' => $errors
			];
		}
	}

	/**
	 * Removes a file based on the field configuration and record data.
	 *
	 * Constructs the expected file path using the provided field info and deletes it if found.
	 *
	 * @param array       $field     Field configuration (e.g. folder, filename template, extensions)
	 * @param array       $data      Data record with UID and other variables used in the path
	 * @param string|null $ext       Optional extension override; if null, it is auto-detected
	 * @return bool                  True if the file was successfully deleted, false otherwise
	 */
	private function fileRemove(array $field, array $data, ?string $ext = null): bool
	{
		// Determine the file extension
		if ($ext) {
			// Provided externally
		} elseif (!empty($field['settings']['extension_field']) && !empty($data[$field['settings']['extension_field']])) {
			$ext = $data[$field['settings']['extension_field']];
		} elseif (!empty($field['settings']['extension'])) {
			$ext = $field['settings']['extension'];
		} elseif (!empty($data['extension'])) {
			$ext = $data['extension'];
		}

		// Build destination filename
		if ($ext) {
			if (!empty($field['settings']['filename'])) {
				$destinationFilename = str_replace('%uid%', $data['uid'], $field['settings']['filename']);
				$destinationFilename = $this->getTwigFromHtml($destinationFilename, $data);

				// Append extension if not templated
				if (!str_contains($destinationFilename, '{{extension}}')) {
					$destinationFilename .= '.' . $ext;
				}
			} else {
				$destinationFilename = $data['uid'] . '.' . $ext;
			}
		} else {
			// Extension-less fallback path
			if (empty($field['settings']['filename'])) {
				$destinationFilename = $data['uid'] . '.' . ($field['settings']['extension'] ?? '');
			} else {
				$destinationFilename = $field['settings']['filename'];
				if (!empty($data['uid'])) {
					$destinationFilename = str_replace('%uid%', $data['uid'], $destinationFilename);
				}
				if (!empty($data['filename_original'])) {
					$destinationFilename = str_replace('%filename_original%', $data['filename_original'], $destinationFilename);
				}
				$destinationFilename = $this->getTwigFromHtml($destinationFilename, $data);
			}
		}

		// Final file path
		$folder = rtrim(root_doc, '/') . $field['settings']['folder'];
		$file = $folder . '/' . $destinationFilename;
		$file = $this->getTwigFromHtml($file, $data);

		// Attempt to remove the file
		return $this->unlink($file);
	}

	/**
	 * Loads YouTube metadata via API
	 * @param string $id
	 * @return mixed
	 */

	private function getYouTubeData($id)
	{
		$key = $this->getApiKey('youtube');
		if (!$key || !$id) return;

		$url = 'https://www.googleapis.com/youtube/v3/videos?id=' . $id . '&key=' . $key . '&part=snippet';

		$json = $this->fileCurl($url);
		if ($json) {
			$json = json_decode($json, true);

			if (!@$json['items']) {
				$result = false;
			} else {

				$title = @$json['items'][0]['snippet']['title'];
				$result = $json['items'][0]['snippet']['thumbnails'];

				$result = array_pop($result);
				$result = array(
					'title' => $title,
					'cover' => $result['url']
				);
			}
		} else {
			$result = false;
		}
		return $result;
	}

	/**
	 * Loads Vimeo file metadata via public API
	 * @param string $id
	 * @return mixed
	 */

	private function getVimeoData($id)
	{
		$id = explode('/', $id)[0];
		$key = $this->getApiKey('vimeo');
		if ($key) return $this->getVimeoFilenameAdvanced($id, $key);
		else {
			$json = $this->fileCurl('http://vimeo.com/api/v2/video/' . $id . '.json');
			if ($json) {
				$json = json_decode($json);
				$result = @$json[0]->thumbnail_large;
			} else $result = false;
		}
		return $result;
	}

	/**
	 * Loads Vimeo file metadata via private token
	 * @param string $id
	 * @param array $keys
	 * @return array
	 */

	private function getVimeoFilenameAdvanced($id, $keys): array
	{
		require_once($this->cms_folder . '/plugins/import_cover/vimeo/autoload.php');
		$lib = new \Vimeo\Vimeo($keys['client'], $keys['secret']);

		$lib->setToken($keys['token']);
		$data = $lib->request('/videos/' . $id);

		if (!empty($data['body'])) {
			$title = @$data['body']['name'];
			$author = @$data['body']['user']['name'];
			$sources = @$data['body']['files'];
			$data = @$data['body']['pictures']['sizes'];
			if ($data) $data = array_pop($data);
			if ($data) $filename = $data['link'];
		} else return [];

		return (['cover' => $filename, 'title' => $title, 'sources' => $sources, 'author' => $author]);
	}

	/**
	 * Gets video file ID3 tags
	 * @param string $type
	 * @param string $file
	 * @return mixed
	 */

	private function getFileAuto($type, $file)
	{
		$file = explode('?', $file)[0];
		switch ($type) {
			case "duration":
				$getID3 = new JamesHeinrich\GetID3\GetID3();
				$ThisFileInfo = $getID3->analyze($file);
				$result = @$ThisFileInfo['playtime_seconds'];
				break;
		}
		if ($result) return ['value' => $result];
	}

	/**
	 * Performs a write operation on an external (related) model.
	 *
	 * This is typically used for a "table" type field that stores multiple rows in
	 * an external model (e.g., sub-items of a parent record).
	 *
	 * @param array  $field  The field definition array, including 'outside' config.
	 * @param array  $data   Array of rows (usually from a form or editor) to write.
	 * @param array  $record The parent record data, used to reference parent ID.
	 * @return void
	 */

	private function writeOutside(array $field, array $data, array $record): void
	{
		// Only applicable for fields of type 'table'
		if ($field['type'] !== 'table') {
			return;
		}

		// Prepare deletion filter for existing records linked to the parent
		$parentKey = $field['outside']['parent'];
		$recordIdKey = $field['outside']['id'];
		$parentId = $record[$recordIdKey] ?? null;

		if ($parentId === null) {
			return; // Cannot proceed without parent ID
		}

		$filter = [$parentKey => $parentId];

		// Delete existing related rows
		$this->apporm->delete($field['outside']['model'], $filter);

		// Prepare new rows to insert
		foreach ($data as $index => $row) {
			$newRow = [$parentKey => $parentId];

			foreach ($row as $columnIndex => $value) {
				$outsideField = $field['settings']['outside_fields'][$columnIndex] ?? null;
				if ($outsideField) {
					$newRow[$outsideField] = $value;
				}
			}

			// Optionally assign order field
			if (!empty($field['outside']['order'])) {
				$newRow[$field['outside']['order']] = $index + 1;
			}

			// Replace original row with mapped row
			$data[$index] = $newRow;
		}

		// Insert the new data rows into the external model
		$this->apporm->post($field['outside']['model'], $data, true);
	}

	/**
	 * Get temporary S3 bucket filename
	 * @param string $ext optional
	 * @return string
	 */

	public function s3GetTempFilename(?string $ext = null): string
	{
		$f = $this->temp_folder . '/' . uniqid();
		$f = str_replace('//', '/', $f);
		if ($ext) $f .= '.' . $ext;
		return $f;
	}

	/**
	 * Enhances m5_files function to handle S3
	 * @param string $f
	 * @return string
	 */

	public function md5_file($f)
	{
		if ($this->s3) return $this->s3->file_time($f);
		else return md5_file($f);
	}

	/**
	 * Enhances folder_exists function to handle S3
	 * @param string $f
	 * @return boolean
	 */

	public function folder_exists($f)
	{
		if ($this->s3) return true;
		else return file_exists($f);
	}

	/**
	 * Enhances file_exists function to handle S3
	 * @param string $f
	 * @return boolean
	 */

	public function file_exists($f): bool
	{
		if ($this->s3) return $this->s3->file_exists($f);
		else return file_exists($f);
	}

	/**
	 * Updates imagejpeg function with S3 support
	 * @param mixed $image
	 * @param string $filename
	 * @return null
	 */

	private function imageJpeg($image, $filename)
	{
		if ($this->s3) {
			$f = $this->s3GetTempFilename();
			imagejpeg($image, $f);
			$this->s3->copy($f, $filename);
		} else
			imagejpeg($image, $filename);
	}


	/**
	 * Updates HTML content from CKEditor to handle media uploads and metadata syncing.
	 *
	 * This function processes embedded images from the temp folder in CKEditor HTML,
	 * uploads them to the target model, and synchronizes associated media data (e.g. alt, caption).
	 * It supports integration with a custom "uho_media" plugin and replaces image paths accordingly.
	 *
	 * @param string $html             The HTML content from CKEditor
	 * @param object $parent_model     The parent model object (used for relation)
	 * @param string $media_model_name The name of the media model to use
	 * @param array  $field            Field configuration, may include media plugin settings
	 * @return array                   An array containing:
	 *                                 - 'html': updated HTML content
	 *                                 - 'post': list of new media entries to create
	 *                                 - 'put': list of media entries to update
	 *                                 - 'delete': list of media entries to delete
	 */
	private function htmlMediaUpdate($html, $parent_model, $media_model_name, $field): array
	{
		$uho_media_replacer = !empty($field['settings']['media_field']);
		//$uho_media_filename = $this->cms_folder . '/public/ckeditor/plugins/uho_media/icons/uho_media.png';
		$uho_media_filename = 'uho_media.png';

		$new_media = [];     // New images to upload
		$updated_media = []; // Existing media metadata to update
		$deleted_media = []; // Media records to remove

		$media_model = $this->getSchema($media_model_name);
		$image_field = _uho_fx::array_filter($media_model['fields'], 'field', 'image', ['first' => true]);

		// Normalize upload path
		$html = str_replace('../../../public/upload/', '/public/upload/', $html);

		// --- STEP 1: Process newly uploaded temp images ---

		$search = $this->temp_path . '/upload';

		$max = 100;
		while (strpos(' ' . $html, $search) && $max-- > 0) {

			$i1 = strpos($html, $this->temp_path . '/upload');
			$i2 = strpos($html, '"', $i1 + 10);

			$uid = uniqid();
			$source = $_SERVER['DOCUMENT_ROOT'] . substr($html, $i1, $i2 - $i1);

			$image_type = 'image';

			$upload_result = $this->imageUpload($image_field, ['uid' => $uid], $uid, false, ['source' => $source], $image_type);

			if (!empty($upload_result['result'])) {
				$new_media[] = [
					'model' => $media_model_name,
					'value' => [
						'model'    => $parent_model,
						'model_id' => '%record_id%',
						'type' => 'image',
						'uid'      => $uid,
						'extension' => $upload_result['extension']
					]
				];
			}

			// Replace src with a placeholder or plugin icon
			$replacement = $uho_media_replacer ? 'new_' . $uid : $uho_media_filename;
			$html = substr($html, 0, $i1) . $replacement . substr($html, $i2);
		}

		// --- STEP 2: Replace placeholder src and extract metadata (alt, caption) ---

		if ($uho_media_replacer) {
			$max = 100;
			$order = 0;
			$uids = [];

			while (strpos(' ' . $html, '<img ') && $max-- > 0) {
				$i1 = strpos($html, '<img ');
				$i2 = strpos($html, '>', $i1 + 1);

				$j1 = strpos($html, 'src="', $i1);
				$j2 = strpos($html, '"', $j1 + 5);

				// Extract alt attribute
				$alt1 = strpos($html, 'alt="', $i1);
				$alt2 = strpos($html, '"', $alt1 + 5);
				$alt = ($alt1 && $alt2 > $alt1) ? substr($html, $alt1 + 5, $alt2 - $alt1 - 5) : '';

				// Extract figcaption content
				$fig1 = strpos($html, '<figcaption>', $i1);
				$fig2 = strpos($html, '</figcaption>', $fig1);
				$fig = ($fig2 > $fig1 && ($fig1 - $i2) < 10) ? substr($html, $fig1 + 12, $fig2 - $fig1 - 12) : '';

				$order++;
				$src = substr($html, $j1 + 5, $j2 - $j1 - 5);

				if (str_starts_with($src, 'new_')) {
					$uid = substr($src, 4);
					$uids[] = $uid;

					foreach ($new_media as &$media) {
						if ($media['value']['uid'] === $uid) {
							$media['value']['model_id_order'] = $order;
							$media['value']['alt'] = $alt;
							$media['value']['caption'] = $fig;
							break;
						}
					}
				} else {
					// For existing images: extract UID from filename
					$parts = explode('.', explode('?', basename($src))[0]);
					$uid = $parts[0] ?? '';
					$uids[] = $uid;

					$updated_media[] = [
						'model' => $media_model_name,
						'value' => [
							'model_id_order' => $order,
							'alt'     => $alt,
							'caption' => $fig
						],
						'filter' => ['uid' => $uid]
					];
				}

				// Temporarily replace <img> to avoid reprocessing
				if ($i2 > $i1) {
					$html = substr($html, 0, $i1) . '<igm src="' . $uho_media_filename . '">' . substr($html, $i2 + 1);
				} else {
					break;
				}
			}

			// Restore <img> tags from <igm>
			$html = str_replace('<igm', '<img', $html);

			// Identify deleted images by excluding current UIDs
			$deleted_media[] = [
				'model' => $media_model_name,
				'value' => [
					'model_id' => '%record_id%',
					'uid' => ['operator' => '!=', 'value' => $uids]
				]
			];

			// --- STEP 3: Flatten <figure class="image"> to just the <img> tag ---

			$max = 100;
			while ($max-- > 0 && strpos($html, '<figure class="image">') !== false) {
				$i1 = strpos($html, '<figure class="image">');
				$i2 = strpos($html, '</figure>', $i1);

				$inside = substr($html, $i1, $i2 - $i1 + 9);
				$j1 = strpos($inside, '<img');
				$j2 = strpos($inside, '>', $j1);

				$imgOnly = substr($inside, $j1, $j2 - $j1 + 1);
				$html = substr($html, 0, $i1) . $imgOnly . substr($html, $i2 + 9);
			}
		}

		$result = [
			'html'   => $html,
			'post'   => $new_media,
			'put'    => $updated_media,
			'delete' => [], //$deleted_media
		];

		return $result;
	}

	/*
		Uploading images and carousel images from EDITORJS
		to media model

		$parent_model --> media model name
		$field	--> blocks field
		$media_model_name 
	*/
	private function blocksMediaUpdate($json, string $parent_model, string $media_model_name, array|null $media_filters, array $field): array
	{

		//$uho_media_replacer = !empty($field['settings']['media_field']);
		$existing_uids = [];

		$new_media = [];     // New images to upload
		$updated_media = []; // Existing media metadata to update
		$deleted_media = []; // Media records to remove

		$media_model = $this->getSchema($media_model_name);

		$image_field = _uho_fx::array_filter($media_model['fields'], 'field', 'image', ['first' => true]);

		if ($media_filters)
			$image_field = $this->fillPatternTwigRecursive($image_field, $media_filters);

		// --- STEP 1: Process newly uploaded temp images ---

		if (!is_array($json)) $json = json_decode($json, true);

		foreach ($json['blocks'] as $k => $block) {
			switch ($block['type']) {

				/*
					IMAGE BLOCK
				*/
				case "image":

					$img = $block['data']['file']['url'] ?? null;
					$dir = explode('/', $img)[1];

					$base64 = substr($img, 0, 5) == 'data:';
					$tempdir = ('/' . $dir == $this->temp_path);

					// standard new editorJS image
					if ($base64 || $tempdir) {

						$uid = uniqid();
						$image_type = 'image';

						if ($base64) $params = ['source_base64' => $img];
						else $params = ['source' => $img];

						$upload_result = $this->imageUpload(
							$image_field,
							['uid' => $uid],
							$uid,
							false,
							$params,
							$image_type
						);

						if (
							!empty($upload_result['result'])
							&& !empty($upload_result['images'][0])
						) {
							$existing_uids[] = $uid;
							$json['blocks'][$k]['data']['file']['url'] = $upload_result['images'][0];
							$new_media_item = [
								'model' => $media_model_name,
								'value' => [
									'model'    => $parent_model,
									'model_id' => '%record_id%',
									'type' => 'image',
									'uid'      => $uid,
									'extension' => $upload_result['extension']
								]
							];
							if ($media_filters) $new_media_item['value'] = array_merge(
								$new_media_item['value'],
								$media_filters
							);
							$new_media[] = $new_media_item;
						}
					} else {
						// already uploaded previously, let's add to existing_uids to prevent deletion
						$img = basename(explode('?', $img)[0]);
						$img = explode('.', $img)[0];
						if ($img) $existing_uids[] = $img;
					}

					break;

				/*
					CAROUSEL BLOCK
				*/
				case "carousel":

					$items = $block['data'];

					foreach ($items as $item_key => $item) {

						$img = $item['url'] ?? null;
						$dir = explode('/', $img)[1];
						if ('/' . $dir == $this->temp_path) {
							// it's a new image, let's upload
							$uid = uniqid();
							$image_type = 'image';

							$upload_result = $this->imageUpload(
								$image_field,
								['uid' => $uid],
								$uid,
								false,
								['source' => $img],
								$image_type
							);

							if (!empty($upload_result['result'])) {
								$existing_uids[] = $uid;
								$json['blocks'][$k]['data'][$item_key]['url'] = $upload_result['images'][0];
								$new_media[] = [
									'model' => $media_model_name,
									'value' => [
										'model'    => $parent_model,
										'model_id' => '%record_id%',
										'type' => 'image',
										'uid'      => $uid,
										'extension' => $upload_result['extension']
									]
								];
							}
						} else {
							// already uploaded previously, let's add to existing_uids to prevent deletion
							$img = basename(explode('?', $img)[0]);
							$img = explode('.', $img)[0];
							if ($img) $existing_uids[] = $img;
						}
					}
					break;
			}
		}

		$deleted_media_item = [
			'model' => $media_model_name,
			'value' => [
				'model_id' => '%record_id%',
				'model' => $parent_model,
				'uid' => ['operator' => '!=', 'value' => $existing_uids]
			]
		];
		if ($media_filters) $deleted_media_item['value'] = array_merge($deleted_media_item['value'], $media_filters);

		$deleted_media[] = $deleted_media_item;

		// temporary disable
		// $deleted_media=[];


		$result = [
			'json'   => json_encode($json),
			'post'   => $new_media,
			'put'    => $updated_media,
			'delete' => $deleted_media
		];

		return $result;
	}

	/**
	 * Loads a remote file via cURL.
	 *
	 * Performs a simple HTTP GET request and returns the response body.
	 *
	 * @param string $url The URL to request.
	 * @return string|false The response body on success, or false on failure.
	 */
	private function fileCurl(string $url)
	{
		$ch = curl_init();

		// Set cURL options
		curl_setopt($ch, CURLOPT_URL, $url);                // Target URL
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);     // Return result instead of printing
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);        // Timeout after 5 seconds

		$response = curl_exec($ch); // Execute the request
		curl_close($ch);            // Close the handle

		return $response;           // Return the fetched content or false on error
	}

	/**
	 * Adds _uho_client object log enrtry
	 * @param string $action
	 * @return null
	 */

	private function logsAdd($action)
	{
		$this->clients->logsAdd($this->logs_model . '::' . $this->logs_id . '::' . $action);
	}

	/**
	 * Converts filename to webp extension if applicable.
	 * @param string $filename
	 * @param array $exts Optional array of valid extensions to convert
	 * @return null
	 */

	private function jpg2webp($filename, $exts = ['jpg', 'gif', 'png'])
	{
		$f = explode('.', $filename);
		$ext = array_pop($f);
		if (in_array($ext, $exts) && $f) {
			array_push($f, 'webp');
			return implode('.', $f);
		}
	}

	/**
	 * Enhances imagewebp function with S3 support
	 * @param mixed $image
	 * @param string $filename
	 * @return null
	 */

	private function imageWebp($image, $filename)
	{
		if ($this->s3) {
			$f = $this->s3GetTempFilename();
			imagewebp($image, $f);
			$this->s3->copy($f, $filename);
		} else
			imagewebp($image, $filename);
	}


	/**
	 * Updates the destination paths for image files based on field configuration and data.
	 *
	 * This method builds the destination file paths for original and high-resolution (x2) images.
	 * It supports optional S3-based path generation and handles dynamic folder/filename resolution.
	 *
	 * @param array  $field    Field configuration array (must contain 'folder', 'images', etc.)
	 * @param array  $data     Data record containing keys used in path patterns and filename substitution
	 * @param string $filename Optional filename to use instead of generating from UID
	 * @param bool   $s3       If true and S3 is configured, returns destination using S3 path
	 * @return array           Associative array with keys: 'images' (list of image paths) and 'extension'
	 */
	private function updateImageDest(array $field, array $data, $filename = '', bool $s3 = false): array
	{
		// Resolve dynamic folder path using templating and data
		if (!empty($field['settings']['folder'])) {
			$field['settings']['folder'] = $this->fillPattern($field['settings']['folder'], ['keys' => $data]);
			$field['settings']['folder'] = $this->getTwigFromHtml($field['settings']['folder'], $data);
		}

		// Base directory path (local or S3)
		$dir = rtrim(root_doc, '/') . $field['settings']['folder'] . '/';
		if ($this->s3 && $s3) {
			$dir = rtrim($this->s3->getFilenameWithHost($field['settings']['folder']), '/') . '/';
		}

		// Determine file extension
		$extension = 'jpg';
		if (!empty($field['settings']['extension_field']) && !empty($field['settings']['extensions'])) {
			if (!$filename) {
				$extension = $data[$field['settings']['extension_field']] ?? 'jpg';
			} else {
				$extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
				if ($extension === 'jpeg') {
					$extension = 'jpg';
				}
			}

			// Validate extension against allowed list
			if (!in_array($extension, $field['settings']['extensions'], true)) {
				$extension = 'jpg';
			}
		} elseif (!empty($field['settings']['extensions']) && count($field['settings']['extensions']) === 1) {
			$extension = $field['settings']['extensions'][0];
		}

		// Generate the base filename
		if (empty($field['settings']['filename'])) $destinationFilename = $data['uid'] . '.' . $extension;
		else {
			if (isset($data['id'])) $destinationFilename =  str_replace('%id%', $data['id'], $field['settings']['filename']) . '.' . $extension;
			else $destinationFilename =  $field['settings']['filename'] . '.' . $extension;
			if (isset($data['uid'])) $destinationFilename =  str_replace('%uid%', $data['uid'], $destinationFilename);
		}



		// Build destination paths for each image size (e.g., thumb, preview, etc.)
		foreach ($field['images'] as $k => $imageConfig) {
			$dest     = $dir;
			$destX2   = $dir;

			// Append subfolders if defined
			if (!empty($imageConfig['folder'])) {
				$dest   .= $imageConfig['folder'] . '/';
				$destX2 .= $imageConfig['folder'] . '_x2/';
			}

			// Determine filename for this image variant
			if (!empty($imageConfig['filename'])) {
				$filledFilename = $this->fillPattern($imageConfig['filename'], ['keys' => $data]) . '.' . $extension;
				$dest   .= $filledFilename;

				// If no folder defined, add fallback x2 folder
				if (empty($imageConfig['folder'])) {
					$destX2 .= 'x2/';
				}
				$destX2 .= $filledFilename;
			} else {
				$dest   .= $destinationFilename;
				$destX2 .= $destinationFilename;
			}

			// Save calculated paths back to the field config
			$field['images'][$k]['destination']     = $dest;
			$field['images'][$k]['destination_x2']  = $destX2;
		}

		return [
			'images'    => $field['images'],
			'extension' => $extension,
		];
	}


	/**
	 * Retrieves the dimensions (width and height) of image files defined by a field configuration.
	 *
	 * @param mixed $field Field definition or configuration used to locate images.
	 * @param mixed $data  Data related to the record that may affect image destination paths.
	 * @return array Associative array of image sizes, e.g., ['thumb' => [width, height], 'thumb_x2' => [width, height]]
	 */

	private function getImageSizes($field, $data): array
	{
		$dest = $this->updateImageDest($field, $data, '', true);
		$result = [];

		foreach ($dest['images'] as $image) {
			$folder = $image['folder'] ?? null;
			$destination = $image['destination'] ?? null;

			// Check and get size of the standard resolution image
			if ($folder && $destination && is_file($destination)) {
				$size = getimagesize($destination);
				if (!empty($size[0]) && !empty($size[1])) {
					$result[$folder] = [$size[0], $size[1]];
				}
			}

			// Check and get size of the high-resolution (@2x) image, if available
			if (!empty($image['destination_x2']) && is_file($image['destination_x2'])) {
				$sizeX2 = getimagesize($image['destination_x2']);
				if (!empty($sizeX2[0]) && !empty($sizeX2[1])) {
					$result[$folder . '_x2'] = [$sizeX2[0], $sizeX2[1]];
				}
			}
		}

		return $result;
	}

	function text2array(string $text, $max_chunk_length = 5000)
	{
		$paragraphs = explode("\n", $text);
		$chunks = [];
		$currentChunk = '';

		foreach ($paragraphs as $paragraph) {
			if (mb_strlen($currentChunk . "\n" . $paragraph) > $max_chunk_length) {
				$chunks[] = trim($currentChunk);
				$currentChunk = $paragraph;
			} else {
				$currentChunk .= ($currentChunk === '' ? '' : "\n") . $paragraph;
			}
		}
		if ($currentChunk !== '') {
			$chunks[] = trim($currentChunk);
		}

		return $chunks;
	}

	private function translateClassic($data, $translate, $prompt = null)
	{
		foreach ($translate as $v) {
			$input = $v['source']['value'];
			$input = $this->text2array($input, 5000);
			$apiKey = $this->getApiKeys('google_api')['key'] ?? null;
			if (!$apiKey) return $data;
			$url = 'https://translation.googleapis.com/language/translate/v2?key=' . urlencode($apiKey);

			foreach ($v['destination'] as $dest) {

				$full_text = [];

				foreach ($input as $chunk) {

					$payload = json_encode([
						'q'      => $chunk,
						'target' => $dest['language'],
						'format' => 'text'
					]);

					$response = _uho_fx::fileCurl($url, [
						'post' => true,
						'json' => true,
						'content-type' => 'application/json'
					], $payload);

					$response = json_decode($response, true);

					$text = $response['data']['translations'][0]['translatedText'] ?? null;

					if ($text) {
						$text = html_entity_decode($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
						$full_text[] = $text;
					} else {
						//print_r($response); // debug output before exiting
						//exit('no text');
						return $data; // error
					}
				}

				$data[$dest['field']] = implode("\n", $full_text);
			}
		}

		return $data;
	}

	private function translateAI($data, $translate, $prompt = null)
	{

		if (!$prompt) {
			$prompt = 'Translate contents of the provided JSON structure.

Requirements:
1. Maintain the exact JSON schema and key names without altering the structure.
2. Output valid, raw JSON only.';
		}

		$full_prompt = $prompt .= '
' . json_encode($translate);

		$output = $this->runAI('gemini', $full_prompt);

		if (!$output['result']) return $data;

		$response = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $output['response']);

		$output = json_decode($response, true);

		if ($output)
			foreach ($output as $fields)
				foreach ($fields['destination'] as $field) {
					$f = $field['field'];
					if ($field['value']) //&& array_key_exists($f, $data))
					{
						$val = $field['value'];
						if (in_array($field['type'], ['table','blocks']) && is_string($val)) {
							$val = json_decode($val, true);
						}
						$data[$f] = $val;
						//echo ($field['field'] . '=' . $val . "\n");
					}
				};

		return $data;
	}
}
