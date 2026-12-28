<?php

namespace Iquesters\Foundation\Http\Controllers;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Iquesters\Foundation\Constants\EntityStatus;
use Iquesters\Foundation\Models\MasterData;
use Iquesters\Foundation\Support\MasterList;
use Iquesters\Foundation\System\Traits\Loggable;

class MasterDataController extends Controller
{
    use Loggable;

    /** A list whose keys the code works with (MasterList: a locked list) takes no new ones. */
    private const LOCKED_LIST = 'The app uses the keys of this list, so no key can be added to it.';

    // Display a listing of master data
    public function index()
    {
        try {
            static::logDebug('Fetching all master data');

            $isSuperAdmin = Auth::user()->hasRole('super-admin');
            if (! $isSuperAdmin) {
                static::logWarning('User is not a super admin', ['user_id' => Auth::user()->id]);

                return redirect()
                    ->back()
                    ->with('error', 'You dont have permission to access masterdata.');
            }
            $statuses = $isSuperAdmin
                ? [EntityStatus::ACTIVE, EntityStatus::INACTIVE]
                : null;
            $masterData = MasterData::with('metas')
                ->when($statuses, function ($query, $statuses) {
                    return $query->whereIn('status', $statuses);
                })
                ->get();

            static::logDebug('Master data fetched successfully', [
                'count' => $masterData->count(),
                'is_super_admin' => $isSuperAdmin,
            ]);

            return view('foundation::master_data.index', [
                'masterData' => $masterData,
                'selectedNode' => null,
                'parentNode' => null,
                'childNodes' => null,
            ]);
        } catch (Exception $e) {
            static::logError('Error fetching master data', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()
                ->back()
                ->with('error', 'An error occurred while fetching master data.');
        }
    }

    public function show(MasterData $master_datum)
    {
        try {
            $isSuperAdmin = Auth::user()->hasRole('super-admin');
            if (! $isSuperAdmin) {
                static::logWarning('User is not a super admin', ['user_id' => Auth::user()->id]);

                return redirect()
                    ->back()
                    ->with('error', 'You dont have permission to access masterdata.');
            }
            $masterData = MasterData::with('metas')->get();
            $selectedNode = $master_datum;
            $parentNode = $selectedNode->parent;
            $childNodes = $selectedNode->children;

            return view('foundation::master_data.index', [
                'masterData' => $masterData,
                'selectedNode' => $selectedNode,
                'isLocked' => MasterList::isLocked($selectedNode),
                'parentNode' => $parentNode,
                'childNodes' => $childNodes,
            ]);
        } catch (Exception $e) {
            static::logError('Error showing master data details', ['error' => $e->getMessage()]);

            return redirect()->route('master-data.index')->with('error', 'Error loading master data details');
        }
    }

    // Store newly created master data
    public function store(Request $request)
    {
        try {
            static::logDebug('Starting master data creation process');
            $user = Auth::user();

            $request->validate([
                'key' => 'required|string|max:255',
                'value' => 'nullable|string',
                'parent_id' => 'nullable|integer',
                'meta_keys' => 'nullable|array',
                'meta_values' => 'nullable|array',
            ]);

            // Set parent_id to 0 if not provided
            $parentId = $request->parent_id ?? 0;
            if (MasterList::isLockedList((int) $parentId)) {
                return redirect()->back()->with('error', self::LOCKED_LIST);
            }

            // Create master data
            $masterData = MasterData::create([
                'key' => $request->key,
                'value' => $request->value,
                'parent_id' => $parentId,
                'status' => 'active',
                'created_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            static::logInfo('Master data created successfully', ['id' => $masterData->id]);

            // Add meta data
            if ($request->meta_keys && $request->meta_values) {
                static::logDebug('Adding meta data to master data', ['meta_keys' => $request->meta_keys, 'meta_values' => $request->meta_values]);
                foreach ($request->meta_keys as $index => $key) {
                    if (! empty($key)) {
                        static::logDebug('Setting meta value', ['key' => $key, 'value' => $request->meta_values[$index]]);
                        $masterData->setMetaValue($key, $request->meta_values[$index], $user->id);
                    }
                }
            }

            static::logDebug('Master data creation process completed successfully');

            return redirect()->back()->with('success', 'Master data created successfully.');
        } catch (Exception $e) {
            static::logError('Error creating master data', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while creating master data.');
        }
    }

    // Update master data
    public function update(Request $request, MasterData $master_datum)
    {
        try {
            static::logDebug('Starting master data update process', ['id' => $master_datum->id]);
            $user = Auth::user();

            $request->validate([
                'key' => 'required|string|max:255',
                'value' => 'nullable|string',
                'parent_id' => 'nullable|integer',
                'meta_keys' => 'nullable|array',
                'meta_values' => 'nullable|array',
            ]);

            // Set parent_id to 0 if not provided
            $parentId = $request->parent_id ?? 0;
            // The code works with these keys (MasterList: a locked list): only the name may change.
            if (MasterList::isLocked($master_datum)
                && ($request->key !== $master_datum->key || (int) $parentId !== (int) $master_datum->parent_id)) {
                return redirect()->back()->with('error', 'The app uses this key. Only its value can be changed.');
            }
            // Moved there from another list.
            if ((int) $parentId !== (int) $master_datum->parent_id && MasterList::isLockedList((int) $parentId)) {
                return redirect()->back()->with('error', self::LOCKED_LIST);
            }
            $master_data = MasterData::find($master_datum->id);
            // Update master data
            $master_data->update([
                'key' => $request->key,
                'value' => $request->value,
                'parent_id' => $parentId,
                'updated_by' => $user->id,
            ]);

            static::logInfo('Master data updated successfully', ['id' => $master_data->id]);

            // Delete existing metas and add new ones
            // $master_data->metas()->delete();
            static::logDebug('Existing meta data deleted', ['id' => $master_data->id]);

            if ($request->meta_keys && $request->meta_values) {
                static::logDebug('Adding new meta data to master data', ['meta_keys' => $request->meta_keys, 'meta_values' => $request->meta_values]);
                foreach ($request->meta_keys as $index => $key) {
                    if (! empty($key)) {
                        static::logDebug('Setting meta value', ['key' => $key, 'value' => $request->meta_values[$index]]);
                        $master_data->setMetaValue($key, $request->meta_values[$index], $user->id);
                    }
                }
            }

            static::logDebug('Master data update process completed successfully', ['id' => $master_data->id]);

            return redirect()->back()->with('success', 'Master data updated successfully.');
        } catch (Exception $e) {
            static::logError('Error updating master data', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'An error occurred while updating master data.');
        }
    }

    // Delete master data
    public function destroy(Request $request, MasterData $master_datum)
    {
        try {
            static::logDebug('Starting master data deletion process', [
                'id' => $master_datum->id,
                'master_datum' => $master_datum->toArray(),
            ]);

            if (MasterList::isLocked($master_datum)) {
                return redirect()->back()->with('error', 'The app uses this key, so it can\'t be deleted.');
            }

            // Get fresh instance to ensure events trigger
            $masterData = MasterData::findOrFail($master_datum->id);

            $masterData->metas()->delete();

            // Soft delete the master record
            $masterData->update([
                'status' => EntityStatus::DELETED,
                'updated_by' => Auth::id(),
            ]);

            static::logInfo('Master data deleted successfully', ['id' => $masterData->id]);

            return redirect()
                ->back()
                ->with('success', 'Master data deleted successfully.');
        } catch (Exception $e) {
            static::logError('Error deleting master data', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()
                ->back()
                ->with('error', 'An error occurred while deleting master data.');
        }
    }
}
