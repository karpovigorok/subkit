<?php

namespace SubKit\Filament\Resources;

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laravel\Cashier\Subscription;
use SubKit\Enums\SubscriptionInterval;
use SubKit\Filament\Resources\PlanResource\Pages;
use SubKit\Filament\Resources\PlanResource\RelationManagers\AssignmentsRelationManager;
use SubKit\Filament\Resources\PlanResource\RelationManagers\FeaturesRelationManager;
use SubKit\Filament\Resources\PlanResource\RelationManagers\LimitsRelationManager;
use SubKit\Filament\Resources\PlanResource\RelationManagers\ProviderPricesRelationManager;
use SubKit\Models\Plan;

class PlanResource extends Resource
{
    protected static ?string $model = Plan::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?string $navigationLabel = 'Plans';

    protected static string|\UnitEnum|null $navigationGroup = 'Subscriptions';

    protected static ?int $navigationSort = 0;

    // -------------------------------------------------------------------------
    // Form
    // -------------------------------------------------------------------------

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make('Plan details')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label('Name')
                        ->required()
                        ->maxLength(255)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (string $operation, ?string $state, callable $set): void {
                            if ($operation === 'create') {
                                $set('code', Str::slug($state ?? '', '_'));
                            }
                        }),

                    TextInput::make('code')
                        ->label('Code')
                        ->disabled()
                        ->dehydrated(false)
                        ->helperText('Auto-generated from name. Used as the plan identifier in code.'),

                    Select::make('interval')
                        ->label('Billing interval')
                        ->options([
                            SubscriptionInterval::Monthly->value => 'Monthly',
                            SubscriptionInterval::Yearly->value => 'Yearly',
                        ])
                        ->required(),

                    TextInput::make('trial_days')
                        ->label('Trial days')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('0 = no trial'),

                    TextInput::make('price')
                        ->label('Price')
                        ->numeric()
                        ->minValue(0)
                        ->prefix(config('subkit.currency.symbol', '$'))
                        ->placeholder('9.99')
                        ->helperText('Leave empty for free plans.')
                        ->formatStateUsing(fn (?int $state): ?string => $state ? number_format($state / 100, 2) : null)
                        ->dehydrateStateUsing(fn (?string $state): ?int => filled($state) ? (int) round((float) $state * 100) : null),

                    TextInput::make('version')
                        ->label('Version')
                        ->numeric()
                        ->required()
                        ->default(1)
                        ->minValue(1)
                        ->helperText('Increment when plan changes. Never edit an active plan — create a new version instead.'),

                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true)
                        ->helperText('Only active plans appear in the pricing table.'),

                    Toggle::make('is_private')
                        ->label('Private / Custom Plan')
                        ->default(false)
                        ->live()
                        ->helperText('Hidden from public pricing tables. Use the field below to assign this plan directly to specific subscribers.'),

                    Toggle::make('can_cancel')
                        ->label('Can Cancel')
                        ->default(true)
                        ->helperText('When disabled, subscribers cannot cancel this plan from their subscription page.'),
                ]),

            Section::make('Subscription rules (advanced)')
                ->description('Only needed when you sell more than one independent subscription. Otherwise leave the defaults.')
                ->collapsed()
                ->columns(2)
                ->schema([
                    TextInput::make('group')
                        ->label('Group')
                        ->required()
                        ->default('default')
                        ->maxLength(50)
                        ->datalist(fn (): array => Plan::query()->distinct()->orderBy('group')->pluck('group')->all())
                        ->helperText('A subscriber holds one live subscription per group. Plans that replace each other (Starter, Pro) share a group. Leave as "default" unless you sell independent products.'),

                    TextInput::make('tier')
                        ->label('Tier')
                        ->numeric()
                        ->required()
                        ->default(0)
                        ->minValue(0)
                        ->maxValue(65535)
                        ->helperText('Orders plans inside a group: a higher tier is an upgrade, a lower one a downgrade. Leave 0 to order by price.'),
                ]),

            Section::make('Description')
                ->schema([
                    Textarea::make('description')
                        ->label('Description')
                        ->rows(3)
                        ->maxLength(1000),
                ]),

            Section::make('Subscriber Assignments')
                ->schema([
                    Select::make('assignee_ids')
                        ->label('Assigned subscribers')
                        ->multiple()
                        ->searchable()
                        ->visible(fn (Get $get): bool => (bool) $get('is_private'))
                        ->getSearchResultsUsing(function (string $search): array {
                            $model = config('subkit.billable_model');
                            if (! $model) {
                                return [];
                            }
                            $col = config('subkit.billable_search_column', 'email');

                            return $model::where($col, 'like', "%{$search}%")
                                ->limit(50)
                                ->pluck($col, 'id')
                                ->toArray();
                        })
                        ->getOptionLabelsUsing(function (array $values): array {
                            $model = config('subkit.billable_model');
                            if (! $model) {
                                return [];
                            }
                            $col = config('subkit.billable_search_column', 'email');

                            return $model::whereIn('id', $values)
                                ->pluck($col, 'id')
                                ->toArray();
                        })
                        ->afterStateHydrated(function (Set $set, ?Model $record): void {
                            $model = config('subkit.billable_model');
                            if (! $record || ! $model) {
                                $set('assignee_ids', []);

                                return;
                            }
                            $ids = $record->assignments()
                                ->where('assignable_type', $model)
                                ->pluck('assignable_id')
                                ->map(fn ($id) => (string) $id)
                                ->toArray();
                            $set('assignee_ids', $ids);
                        })
                        ->helperText('Search by email. Changes are saved when you save the plan.'),
                ])
                ->visible(fn (Get $get): bool => (bool) $get('is_private')),
        ]);
    }

    // -------------------------------------------------------------------------
    // Table
    // -------------------------------------------------------------------------

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->copyable()
                    ->fontFamily('mono'),

                TextColumn::make('name')
                    ->label('Name')
                    ->searchable(),

                TextColumn::make('group')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('tier')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('interval')
                    ->label('Interval')
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (SubscriptionInterval $state): string => ucfirst($state->value)),

                TextColumn::make('trial_days')
                    ->label('Trial days')
                    ->placeholder('—'),

                TextColumn::make('price')
                    ->label('Price')
                    ->formatStateUsing(fn (?int $state): string => $state
                        ? config('subkit.currency.symbol', '$').number_format($state / 100, 2)
                        : 'Free'
                    ),

                TextColumn::make('version')
                    ->label('Version')
                    ->badge()
                    ->color('gray'),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                IconColumn::make('is_private')
                    ->label('Visibility')
                    ->icon(fn (bool $state): string => $state ? 'heroicon-o-lock-closed' : 'heroicon-o-globe-alt')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'success')
                    ->tooltip(fn (bool $state): string => $state ? 'Private' : 'Public'),

                //                TextColumn::make('providerPrices_count')
                //                    ->label('Providers')
                //                    ->counts('providerPrices')
                //                    ->badge()
                //                    ->color('success'),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (Plan $record): bool => Subscription::whereIn(
                        'stripe_price',
                        $record->providerPrices()->pluck('provider_price_id')
                    )->doesntExist()),
            ])
            ->defaultSort('id', 'asc');
    }

    // -------------------------------------------------------------------------
    // Relations & pages
    // -------------------------------------------------------------------------

    public static function getRelations(): array
    {
        return [
            ProviderPricesRelationManager::class,
            FeaturesRelationManager::class,
            LimitsRelationManager::class,
            AssignmentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPlans::route('/'),
            'create' => Pages\CreatePlan::route('/create'),
            'edit' => Pages\EditPlan::route('/{record}/edit'),
        ];
    }
}
