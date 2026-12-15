<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Кто будет жить: состав, которым снимают квартиру, а не отдельные роли. */
enum ClientOccupant: string implements HasLabel
{
    case OnePerson = 'one_person';
    case Couple = 'couple';
    case SmallFamily = 'small_family';
    case LargeFamily = 'large_family';
    case MotherChild = 'mother_child';
    case FatherChild = 'father_child';
    case Brothers = 'brothers';
    case Sisters = 'sisters';
    case BrotherAndSister = 'brother_and_sister';
    case TwoFemaleStudents = 'two_female_students';
    case TwoMaleStudents = 'two_male_students';
    // 15.12.2026, запрос клиента «больше вариантов»: подбор сравнивает значения как есть, отдельной логики не нужно.
    case Students = 'students';
    case Roommates = 'roommates';
    case Foreigners = 'foreigners';
    case CompanyStaff = 'company_staff';
    case Elderly = 'elderly';

    public function getLabel(): string
    {
        return __('gshome.crm.clients.occupant.'.$this->value);
    }
}
