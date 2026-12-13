<?php

namespace App\Livewire\Concerns;

use App\Photos\PhotoDownload;
use App\Photos\PhotoImage;
use App\Photos\PhotoRefused;
use App\Photos\PhotoRules;
use App\Photos\PhotoStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * The photo of the dish on an edit page (MM-35): take or pick one on a phone,
 * or paste a link, replace it, or remove it.
 *
 * Nothing changes until the form is saved, like every other field: the choice is
 * held (a picked photo is previewed from Livewire's temporary upload), and the
 * save resizes it, or downloads the link once and resizes that, and keeps the two
 * sizes on this machine (PhotoStore). A photo that cannot be used refuses the whole
 * save, with a sentence under the field, and nothing is written.
 *
 * A trait so a kitchen project or a freezer meal can have one later
 * (docs/design.md, "Photos"). The model needs `photo` and `photo_link` columns.
 */
trait EditsPhoto
{
    use WithFileUploads {
        _uploadErrored as livewireUploadErrored;
    }

    /**
     * A photo picked or taken on this page, not saved yet.
     *
     * @var TemporaryUploadedFile|null
     */
    public $photoUpload = null;

    /**
     * A link to a picture, or to a recipe page with one, downloaded when the form
     * is saved.
     */
    public string $photoLink = '';

    /**
     * The household asked to take the photo off; it goes when the form is saved.
     */
    public bool $removingPhoto = false;

    /**
     * Why the photo just picked was not taken, in a sentence. Shown in the photo
     * section rather than as a form error: nothing was saved or refused, so the
     * form's "Nothing was saved" banner would only confuse.
     */
    #[Locked]
    public ?string $photoProblem = null;

    /**
     * The saved photo's key, or null.
     */
    #[Locked]
    public ?string $photo = null;

    /**
     * Where the saved photo was downloaded from, or null for an upload.
     */
    #[Locked]
    public ?string $photoSavedLink = null;

    protected function fillPhotoFrom(Model $model): void
    {
        $this->photo = PhotoStore::exists($model->getAttribute('photo')) ? $model->getAttribute('photo') : null;
        $this->photoSavedLink = $this->photo === null ? null : $model->getAttribute('photo_link');
    }

    /**
     * A picked photo is checked straight away, so a file that will be refused says
     * so before anything else is typed. It also replaces any link or removal.
     */
    public function updatedPhotoUpload(): void
    {
        if (! $this->photoUpload instanceof TemporaryUploadedFile) {
            return;
        }

        $this->resetErrorBag(['photoUpload', 'photoLink']);
        $this->photoProblem = null;

        try {
            PhotoImage::inspect((string) $this->photoUpload->get());
        } catch (PhotoRefused $refused) {
            $this->discardUpload();
            $this->photoProblem = $refused->getMessage();

            return;
        }

        $this->photoLink = '';
        $this->removingPhoto = false;
    }

    /**
     * A link replaces a picked photo or a removal: the last thing chosen wins.
     */
    public function updatedPhotoLink(): void
    {
        if (trim($this->photoLink) === '') {
            return;
        }

        $this->discardUpload();
        $this->removingPhoto = false;
        $this->photoProblem = null;
        $this->resetErrorBag('photoUpload');
    }

    public function removePhoto(): void
    {
        $this->discardUpload();
        $this->photoLink = '';
        $this->removingPhoto = true;
        $this->photoProblem = null;
        $this->resetErrorBag(['photoUpload', 'photoLink']);
    }

    /**
     * Forget whatever was chosen on this page and keep the photo as it is saved.
     */
    public function keepPhoto(): void
    {
        $this->discardUpload();
        $this->photoLink = '';
        $this->removingPhoto = false;
        $this->photoProblem = null;
        $this->resetErrorBag(['photoUpload', 'photoLink']);
    }

    /**
     * What saving will do to the photo, for the page to say: "upload", "link",
     * "remove", or null for nothing.
     */
    public function photoChange(): ?string
    {
        return match (true) {
            $this->photoUpload instanceof TemporaryUploadedFile => 'upload',
            trim($this->photoLink) !== '' => 'link',
            $this->removingPhoto && $this->photo !== null => 'remove',
            default => null,
        };
    }

    /**
     * The picture to show at the top of the form: the one just picked, else the
     * saved one. Null for none (and for a link, which is only fetched on save).
     */
    public function photoPreview(string $size = 'large'): ?string
    {
        if ($this->photoUpload instanceof TemporaryUploadedFile) {
            try {
                return $this->photoUpload->temporaryUrl();
            } catch (Throwable) {
                return null;
            }
        }

        if ($this->photo === null || $this->removingPhoto) {
            return null;
        }

        return route('photos.show', PhotoStore::fileName($this->photo, $size), absolute: false);
    }

    /**
     * @return array<string, mixed>
     */
    protected function photoRules(): array
    {
        return [
            'photoLink' => ['nullable', 'string', 'max:'.PhotoRules::LINK_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function photoMessages(): array
    {
        return [
            'photoLink.max' => 'That link is too long to keep. Copy the picture’s own address instead, or upload it.',
        ];
    }

    /**
     * Resize the picked photo, or download the link and resize that, and keep the
     * two sizes. Called once the rest of the form is valid, so a typo elsewhere
     * never costs a download.
     *
     * @return array{photo: string|null, photo_link: string|null}|null the new columns, or null for no change
     *
     * @throws ValidationException
     */
    protected function preparePhoto(): ?array
    {
        $change = $this->photoChange();
        $this->photoProblem = null;

        if ($change === 'remove') {
            return ['photo' => null, 'photo_link' => null];
        }

        if ($change === null) {
            return null;
        }

        $field = $change === 'upload' ? 'photoUpload' : 'photoLink';
        $link = trim($this->photoLink);

        try {
            $bytes = $change === 'upload'
                ? (string) $this->photoUpload->get()
                : PhotoDownload::fetch($link);

            $key = PhotoStore::put(PhotoImage::resize($bytes));
        } catch (PhotoRefused $refused) {
            if ($change === 'upload') {
                $this->discardUpload();
            }

            throw ValidationException::withMessages([$field => $refused->getMessage()]);
        }

        return ['photo' => $key, 'photo_link' => $change === 'link' ? $link : null];
    }

    /**
     * After the save has committed: the replaced or removed photo's files go, and
     * the page forgets what was chosen. Or, when the save failed, the new files go.
     *
     * @param  array{photo: string|null, photo_link: string|null}|null  $change
     * @param  string|null  $replaced  the key the database held until this save
     */
    protected function settlePhoto(?array $change, bool $saved, ?string $replaced): void
    {
        if ($change === null) {
            return;
        }

        if (! $saved) {
            PhotoStore::delete($change['photo']);

            return;
        }

        if ($replaced !== $change['photo']) {
            PhotoStore::delete($replaced);
        }

        $this->discardUpload();
        $this->photo = $change['photo'];
        $this->photoSavedLink = $change['photo_link'];
        $this->photoLink = '';
        $this->removingPhoto = false;
    }

    /**
     * Livewire's own sentence for an upload that did not arrive names the
     * property and a size in kilobytes. This one says what to do.
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        if ($name !== 'photoUpload') {
            $this->livewireUploadErrored($name, $errorsInJson, $isMultiple);

            return;
        }

        $this->dispatch('upload:errored', name: $name)->self();

        $this->photoProblem = sprintf(
            'That photo did not upload. Milly takes photos up to %d MB: try again, choose a smaller one, or paste a link instead.',
            PhotoRules::maxMegabytes(),
        );
    }

    private function discardUpload(): void
    {
        if ($this->photoUpload instanceof TemporaryUploadedFile) {
            try {
                $this->photoUpload->delete();
            } catch (Throwable) {
                // Livewire clears its temporary uploads after a day anyway.
            }
        }

        $this->photoUpload = null;
    }
}
