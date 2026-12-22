<x-app-layout>
    <div>
        <div
            class="max-w-screen mx-auto bg-gray-900 px-2 py-10 sm:px-6 lg:px-8"
        >
            <h1 class="text-xl font-semibold leading-tight">
                {{ __("DeepskyLog Privacy Policy") }}
            </h1>
            <br />

            {{ __("The majority of information on this site can be accessed without providing any personal information.") }}
            {!! __("In case users want to record observations and get access to a variety of useful tools, the user is asked to register and provide personal information including name, first name and email address.") !!}

            {{ __("This information will be used only for user management and to keep you informed about our activities.") }}

            {!! __("The user has the right at any time, at no cost and upon request, to prohibit the use of his information for the purpose of direct communication.") !!}

            {{ __("Your personal information is never passed on to third parties.") }}
            {!! sprintf(__("You can download all data of your account at any time with %sDownload all my data%s on your profile page: your observations with their drawings, sessions, equipment, locations, observing lists, messages, goals and settings, in one zip file."), "<a class='text-blue-400 underline underline-offset-2' href='" . route("profile.show") . "'>", "</a>") !!}
            <br />
            <br />

            {!! __("In case the registered user has not recorded any information in DeepskyLog within 24 months after registration, his account will be made obsolete and personal information deleted from the database.") !!}
            {{ __("Before the account is deleted, two warnings are sent to the registered email address: one month and one week before the deletion. Recording any information, for example an observation, an instrument or a location, keeps the account.") }}
            <br />
            <br />

            @php
                echo sprintf(__("In case of questions or concerns regarding your personal data, do not hesitate to contact us at %sdeepskylog@groups.io%s."), "<a href='mailto:deepskylog@groups.io'>", "</a>");
            @endphp
        </div>
    </div>
</x-app-layout>
