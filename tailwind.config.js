import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',
    ],

    theme: {
        extend: {
            fontFamily: {
                // Editorial pairing: Fraunces (serif display) + Archivo (grotesque UI).
                sans: ['Archivo', ...defaultTheme.fontFamily.sans],
                serif: ['Fraunces', 'Georgia', ...defaultTheme.fontFamily.serif],
            },
            colors: {
                // Warm paper / ink palette. One restrained accent: deep forest.
                paper: '#FAF6EF',
                surface: '#FFFDF8',
                ink: '#211C15',
                'ink-soft': '#6E6455',
                'ink-faint': '#A39A87',
                line: '#E4DCCB',
                'line-dark': '#C9BFA6',
                forest: '#1F4D3A',
                'forest-deep': '#153627',
                'forest-soft': '#E8EEE9',
                brick: '#9C2B25',
                'brick-deep': '#7C211B',
                'brick-soft': '#F8ECE8',
                honey: '#7F6414',
                'honey-soft': '#F6EED2',
            },
        },
    },

    plugins: [forms],
};
