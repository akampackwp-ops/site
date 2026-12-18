<?php

interface AIProviderInterface
{
    public function getName();
    public function generate(array $messages, array $options = []);
}