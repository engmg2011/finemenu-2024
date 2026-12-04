<?php

namespace App\Http\Controllers;


use App\Actions\MediaAction;
use App\Http\Resources\DataResource;
use App\Jobs\UploadMenuQueue;
use App\Models\Item;
use App\Models\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MediaController extends Controller
{

    public function __construct(private Request $request, private MediaAction $action)
    {
    }

    /**
     * Display a listing of the resource.
     *
     * @return AnonymousResourceCollection
     */
    public function index()
    {
        return DataResource::collection($this->action->list(auth('sanctum')->user()));
    }

    /**
     * Find a media record the current user may manage, 404 otherwise
     * (404 instead of 403 so ids of other businesses are not revealed).
     */
    private function findManageable($id): Media
    {
        $media = Media::find($id);
        if (!$media || !$media->isManageableBy(auth('sanctum')->user())) {
            abort(404, 'Media not found');
        }
        return $media;
    }

    private function authorizeTarget(array $data): void
    {
        if (!Media::userCanTarget(auth('sanctum')->user(),
            $data['mediable_type'] ?? null, $data['mediable_id'] ?? null)) {
            abort(403, "you don't have permission to access this resource");
        }
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function create(Request $request)
    {
        $data = $request->all();
        $this->authorizeTarget($data);
        $data['user_id'] = auth('sanctum')->id();
        return \response()->json($this->action->create($data));
    }

    /**
     * Display the specified resource.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function show($id)
    {
        $this->findManageable($id);
        return \response()->json($this->action->get($id));
    }

    /**
     * Update the specified resource in storage.
     *
     * @param Request $request
     * @param int $id
     * @return JsonResponse
     */
    public function update(Request $request, $id)
    {
        $media = $this->findManageable($id);
        $data = $request->all();
        // The owner and target can't be reassigned to something the user doesn't manage
        unset($data['user_id']);
        if (isset($data['mediable_type']) || isset($data['mediable_id'])) {
            $this->authorizeTarget([
                'mediable_type' => $data['mediable_type'] ?? $media->mediable_type,
                'mediable_id' => $data['mediable_id'] ?? $media->mediable_id,
            ]);
        }
        return \response()->json($this->action->update($id, $data));
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param int $id
     * @return JsonResponse
     */
    public function destroy($id)
    {
        $this->findManageable($id);
        return \response()->json($this->action->delete($id));
    }


    public function postUpload()
    {
        $user_id = auth('sanctum')->user()->id;
        request()->validate(['file' => 'required|file|mimes:jpg,jpeg,png,gif,webp,bmp,avif,heic,mp4,mov,webm,pdf']);
        $file = $this->request->file('file');
        $file_type = $file->getMimeType();

        $file_name = rand(1000, 10000) . '_' . \Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)).".".$file->extension();
        $savePath = $user_id . '/';
        $fixFileName = str_replace(' ', '_', $file_name);
        $fixFileName = preg_replace('/\s+/', '_', $fixFileName);
        // The array contains: regular space, no-break space (U+00A0), narrow no-break space (U+202F)
        $fixFileName = str_replace([' ', ' ', ' '], '_', $fixFileName);
        $storagePath = "storage/" . $savePath . $fixFileName;
        if ($this->request->headers->has('convert-item')) {
            $fullPath = $this->request->header('full-path');
            $myFile = [
                'fullPath' => $fullPath,
                'uploadedFilePath' => $storagePath,
                'fileType' => $file_type
            ];
            $user = [
                'userId' => auth('sanctum')->user()->id,
                'menuId' => request()->header('menu-id'),
                'locale' => request()->header('locale')
            ];

            //UploadMenuQueue::dispatch($myFile, $user);
            $this->action->smartMenuUploader($myFile, $user);
        }

        $this->action->uploadMedia($file, $fixFileName, "public/" . $savePath);

        return response()->json([
            'file' => secure_url($storagePath),
            'item' => $item ?? null,
            'media' => $media ?? null
        ]);
    }

    public function itemMediaSort(Request $request, $businessId, $itemId)
    {
        $request->validate([
           'sortedIds' => 'array',
        ]);
        $data = $request->all();
        $this->assertItemInBusiness($businessId, $itemId);
        $mediaIds = $data['sortedIds'];
        $dbMediaIds = Media::where('mediable_type', Item::class)
            ->where('mediable_id', $itemId)
            ->whereIn('id',$mediaIds)->pluck('id');
        if(count($dbMediaIds) !== count($mediaIds)) {
            abort(400,'Wrong data');
        }
        return response()->json($this->action->sort($data));
    }

    public function itemMediaDelete(Request $request, $businessId, $itemId)
    {
        $request->validate([
           'deletedIds' => 'array',
        ]);
        $data = $request->all();
        $this->assertItemInBusiness($businessId, $itemId);
        $mediaIds = $data['deletedIds'];
        $dbMediaIds = Media::where('mediable_type', Item::class)
            ->where('mediable_id', $itemId)
            ->whereIn('id',$mediaIds)->pluck('id');
        if(count($dbMediaIds) !== count($mediaIds)) {
            abort(400,'Wrong data');
        }
        return response()->json($this->action->deleteMultiple($data));
    }

    private function assertItemInBusiness($businessId, $itemId): void
    {
        $item = Item::find($itemId);
        if (!$item || Media::businessIdOf($item) !== (int) $businessId) {
            abort(404, 'Item not found');
        }
    }

}
