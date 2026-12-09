<?php
/** Scoped REST projections over the existing Woo manifest workspace and carrier journal. */
declare(strict_types=1);
defined('ABSPATH') || exit;

trait WLP_Mcp_Manifests {
	private static function mcp_batch_id(string $key): string {
		return 'woom_' . hash('sha256', $key);
	}

	private static function mcp_batch(string $key, array $batch): array {
		$parcels = array();
		foreach ($batch['shipments'] as $request => $shipment) {
			$parcels[] = array(
				'id' => 'wool_' . hash('sha256', $key . '|' . $request),
				'parent_id' => self::mcp_batch_id($key),
				'kind' => 'label',
				'order_id' => (string) $shipment['order'],
				'package' => $shipment['package'] ?? 'Whole order',
				'dispatch_date' => $batch['day'],
				'state' => $shipment['state'],
				'sandbox' => !empty($batch['config']['sandbox']),
			);
		}
		$manifests = array();
		foreach ($batch['manifests'] ?? array() as $manifest) {
			$manifests[] = array('number' => $manifest['po'], 'confirmed_at' => $manifest['confirmed_at'] ?? null,
				'handoff' => WLP_Contract_Handoff::describe($manifest['handoff'] ?? $batch['config']));
		}
		return array('id' => self::mcp_batch_id($key), 'kind' => 'manifest', 'dispatch_date' => $batch['day'],
			'state' => $batch['state'], 'sandbox' => !empty($batch['config']['sandbox']),
			'confirmation_pending' => !empty($batch['manifest_links']), 'manifests' => $manifests,
			'parcel_count' => count($parcels), 'parcels' => $parcels);
	}

	private static function mcp_labels($raw): array {
		$ids = is_string($raw) ? ($raw === '' ? array() : explode(',', $raw)) : $raw;
		if (!is_array($ids) || array_values($ids) !== $ids || count($ids) > 30 || array_filter($ids, static fn($id) => !is_string($id) || !preg_match('/^wool_[a-f0-9]{64}$/D', $id))) {
			throw new InvalidArgumentException('Invalid Woo parcel selection.');
		}
		if (count(array_unique($ids)) !== count($ids)) { throw new InvalidArgumentException('Select distinct Woo parcels.'); }
		return $ids;
	}

	private static function mcp_preview(array $all, array $ids, string $handoff, int $limit, int $offset): array {
		$snapshot = (array) get_option('wlp_manifest_verification_v1', array());
		$needs = self::workspace_rows($all, $snapshot)['needs'];
		$parcels = array();
		foreach ($needs as $row) {
			$id = 'wool_' . $row['token'];
			$parcels[$id] = array('id' => $id, 'order_id' => (string) $row['order'], 'package' => $row['package'], 'eligible' => true,
				'dispatch_date' => $row['day'], 'sandbox' => $row['sandbox'], 'handed_over' => $row['handed_over']);
		}
		$selected = $ids ? array_intersect_key($parcels, array_flip($ids)) : array_slice($parcels, $offset, $limit, true);
		$count = $ids ? count($selected) : count($parcels);
		$location = $handoff === '' ? null : WLP_Contract_Handoff::resolve($handoff);
		$valid = false;
		if ($ids && $location && count($ids) === $count) {
			try {
				self::finish_day_groups(array('parcels' => array_map(static fn($id) => substr($id, 5), $ids),
					'handoff_id' => $handoff, 'pickup_day' => wp_date('Y-m-d'), 'ready' => 'yes'));
				$valid = true;
			} catch (Throwable $error) { /* A changed or incompatible selection requires a new preview. */ }
		}
		$locations = array();
		foreach (WLP_Contract_Handoff::locations() as $id => $point) { $locations[] = array('id' => $id) + $point; }
		return array('as_of' => gmdate('c'), 'parcels' => array_values($selected), 'count' => $count, 'has_more' => !$ids && $offset + count($selected) < $count,
			'handoff_locations' => $locations, 'selected_handoff' => $location, 'selection_eligible' => $valid,
			'readiness_confirmed' => false, 'max_parcels' => 30, 'live_carrier_lookup' => false);
	}

	/** Read saved parcel candidates or journal records. Carrier calls are reserved for explicit writes. */
	public static function mcp_manifest_read(WP_REST_Request $request) {
		$all = self::read();
		$limit = max(1, min(50, (int) ($request['limit'] ?? 20)));
		$offset = max(0, min(10000, (int) ($request['offset'] ?? 0)));
		try {
			if ($request['operation'] === 'preview_shipping_manifest') {
				return self::mcp_preview($all, self::mcp_labels($request['label_ids'] ?? ''), (string) ($request['handoff_id'] ?? ''), $limit, $offset);
			}
			$kind = $request['kind'] ?: 'manifest';
			$id = $request['id'] ?? '';
			if ($request['operation'] === 'get_shipping_operation') {
				if (!is_string($id) || !preg_match('/^(woom|wool)_[a-f0-9]{64}$/D', $id)) { throw new InvalidArgumentException('Invalid Woo operation ID.'); }
				$kind = str_starts_with($id, 'woom_') ? 'manifest' : 'label';
			} elseif ($request['operation'] !== 'list_shipping_operations' || !in_array($kind, array('manifest', 'label'), true)) {
				throw new InvalidArgumentException('Invalid Woo manifest operation.');
			}
			$pending = rest_sanitize_boolean($request['pending_only'] ?? false);
			$rows = array();
			foreach (array_reverse($all, true) as $key => $batch) {
				$operation = self::mcp_batch($key, $batch);
				if ($kind === 'manifest') {
					if ($id === $operation['id']) { return array('operation' => $operation); }
					unset($operation['parcels']);
					if ($pending ? in_array($batch['state'], array('transmitting', 'awaiting_manifest', 'uncertain'), true) : ($operation['manifests'] || $batch['state'] !== 'open')) { $rows[] = $operation; }
					continue;
				}
				foreach ($operation['parcels'] as $parcel) {
					if ($id === $parcel['id']) { return array('operation' => $parcel); }
					if (!$pending || !in_array($parcel['state'], array('transmitted', 'voided', 'rejected'), true)) { $rows[] = $parcel; }
				}
			}
			if ($id !== '') { return new WP_Error('wlp_manifest_missing', 'Woo shipping operation not found.', array('status' => 404)); }
			return array('rows' => array_slice($rows, $offset, $limit), 'count' => count($rows), 'limit' => $limit, 'offset' => $offset,
				'has_more' => $offset + $limit < count($rows), 'live_carrier_lookup' => false);
		} catch (Throwable $error) {
			return new WP_Error('wlp_manifest_read', 'Woo manifest read unavailable.', array('status' => 400));
		}
	}

	/** Execute one store-specific submission or refresh only its existing carrier links. */
	public static function mcp_manifest_write(WP_REST_Request $request) {
		$input = $request->get_json_params();
		try {
			if (($input['operation'] ?? '') === 'refresh_shipping_manifest') {
				foreach (self::read() as $key => $batch) {
					if (($input['id'] ?? '') !== self::mcp_batch_id($key)) { continue; }
					if (!empty($batch['manifest_links'])) {
						try { self::refresh($key); } catch (Throwable $error) { /* Preserve saved pending evidence if the carrier has not confirmed. */ }
					}
					$operation = self::mcp_batch($key, self::read()[$key]);
					$confirmed = !$operation['confirmation_pending'] && $operation['manifests'] && in_array($operation['state'], array('manifest_ready', 'open'), true);
					return array('operation' => $operation, 'confirmed' => $confirmed,
						'status' => $confirmed ? 'confirmed' : ($operation['confirmation_pending'] ? 'awaiting_confirmation' : 'needs_review'));
				}
				return new WP_Error('wlp_manifest_missing', 'Woo manifest batch not found.', array('status' => 404));
			}
			if (($input['operation'] ?? '') !== 'submit_shipping_manifest' || ($input['ready'] ?? null) !== true || !is_string($input['handoff_id'] ?? null)) {
				throw new InvalidArgumentException('Invalid Woo manifest submission.');
			}
			$ids = self::mcp_labels($input['label_ids'] ?? null);
			$groups = self::finish_day_groups(array('parcels' => array_map(static fn($id) => substr($id, 5), $ids),
				'handoff_id' => $input['handoff_id'], 'pickup_day' => wp_date('Y-m-d'), 'ready' => 'yes'));
			$submitted = 0;
			foreach ($groups as $key => $requests) {
				try {
					self::transmit($key, $requests, $input['handoff_id'], false);
					++$submitted;
				} catch (Throwable $error) { break; }
			}
			$all = self::read();
			$operations = array();
			foreach ($groups as $key => $requests) { $operations[] = self::mcp_batch($key, $all[$key]); }
			$sent_all = $submitted === count($groups);
			return array('operations' => $operations, 'confirmed' => false, 'submitted_batch_count' => $submitted,
				'status' => $sent_all ? 'awaiting_confirmation' : 'needs_review',
				'instruction' => $sent_all ? 'Submitted to Canada Post. Check confirmation by batch ID. Do not resubmit these parcels.'
					: 'Submission stopped. Reconcile the listed batches with Canada Post and Woo Shipping Admin before any new submission.');
		} catch (Throwable $error) {
			return new WP_Error('wlp_manifest_write', 'Woo manifest update unconfirmed. Read the journal before any retry.', array('status' => 409));
		}
	}
}
