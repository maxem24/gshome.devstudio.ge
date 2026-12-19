<?php

namespace App\Livewire;

use App\Crm\Register;
use App\Filament\Pages\RegisterPage;
use App\Models\ListingPin;
use App\Models\User;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * «Драйв» одного сотрудника на странице активности: объекты, взятые в работу в выбранный день,
 * колонки — как на странице «Драйв». Права — Register::query: чужого человека список пуст.
 */
class AgentDrive extends TableWidget
{
    #[Locked]
    public int $person;

    /** День взятия в работу, Y-m-d по Тбилиси. */
    #[Locked]
    public string $day;

    public function table(Table $table): Table
    {
        return $table
            ->heading(__('gshome.activity.drive.heading'))
            ->description(fn (): string => $this->summary())
            ->query(fn (): Builder => $this->pins()
                ->orderByDesc('listing_pins.created_at')->orderByDesc('listing_pins.id'))
            ->columns(RegisterPage::columns(false))
            ->emptyStateHeading(__('gshome.activity.drive.empty'))
            ->defaultPaginationPageOption(10)
            ->paginated([10, 25, 50]);
    }

    /** @return Builder<ListingPin> */
    private function pins(): Builder
    {
        /** @var User $viewer */
        $viewer = Auth::user();

        return Register::query($viewer, ['agent' => $this->person, 'from' => $this->day, 'until' => $this->day]);
    }

    private function summary(): string
    {
        $pins = $this->pins()->get();

        return __('gshome.activity.drive.summary', [
            'total' => $pins->count(),
            'published' => $pins->filter(fn (ListingPin $pin): bool => Register::publishedAt($pin) !== null)->count(),
            'agreed' => $pins->whereNotNull('agreed_price')->count(),
        ]);
    }
}
