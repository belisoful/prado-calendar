<?php

/**
 * TICalComponent class file
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @link https://github.com/belisoful/prado-calendar
 * @license https://github.com/belisoful/prado-calendar/blob/main/LICENSE
 */

namespace Belisoful\Prado\Util\Calendar\ICal;

use Prado\Exceptions\TInvalidDataValueException;

/**
 * TICalComponent class.
 *
 * A `BEGIN` to `END` block: a name, properties in order, and the components inside it. No
 * component or property name is special, so what this package does not know is kept and
 * written back.
 *
 * @author Brad Anderson <belisoful@icloud.com>
 * @since 0.1.0
 */
class TICalComponent
{
	private string $_name;

	/** @var TICalProperty[] */
	private array $_properties = [];

	/** @var TICalComponent[] */
	private array $_components = [];

	/**
	 * @param string $name the component name, such as `VEVENT`.
	 * @throws TInvalidDataValueException when the name is invalid.
	 */
	public function __construct(string $name)
	{
		if (!preg_match('/^[A-Za-z0-9-]+$/D', $name)) {
			throw new TInvalidDataValueException('calendar_component_name_invalid', mb_strimwidth(mb_scrub($name, 'UTF-8'), 0, 80, '…', 'UTF-8'));
		}
		$this->_name = strtoupper($name);
	}

	/**
	 * Copies the components inside too. The properties are immutable, so they are shared.
	 */
	public function __clone()
	{
		$this->_components = array_map(fn (self $component) => clone $component, $this->_components);
	}

	/**
	 * @return string the component name in upper case.
	 */
	public function getName(): string
	{
		return $this->_name;
	}

	/**
	 * @param ?string $name the property name, or null for all of them.
	 * @return TICalProperty[] the properties in order.
	 */
	public function getProperties(?string $name = null): array
	{
		if ($name === null) {
			return $this->_properties;
		}
		$name = strtoupper($name);
		return array_values(array_filter($this->_properties, fn (TICalProperty $property) => $property->getName() === $name));
	}

	/**
	 * @param string $name the property name.
	 * @return ?TICalProperty the first property of that name, or null.
	 */
	public function getProperty(string $name): ?TICalProperty
	{
		$name = strtoupper($name);
		foreach ($this->_properties as $property) {
			if ($property->getName() === $name) {
				return $property;
			}
		}
		return null;
	}

	/**
	 * @param string $name the property name.
	 * @return ?string the plain text of the first property of that name, or null.
	 */
	public function getText(string $name): ?string
	{
		return $this->getProperty($name)?->getText();
	}

	/**
	 * @param TICalProperty $property the property to add after the others.
	 * @return static this component.
	 */
	public function addProperty(TICalProperty $property): static
	{
		$this->_properties[] = $property;
		return $this;
	}

	/**
	 * Puts a property in place of the first of its name and removes the others of that name.
	 * @param TICalProperty $property the property.
	 * @return static this component.
	 */
	public function setProperty(TICalProperty $property): static
	{
		$placed = false;
		$properties = [];
		foreach ($this->_properties as $existing) {
			if ($existing->getName() !== $property->getName()) {
				$properties[] = $existing;
			} elseif (!$placed) {
				$properties[] = $property;
				$placed = true;
			}
		}
		if (!$placed) {
			$properties[] = $property;
		}
		$this->_properties = $properties;
		return $this;
	}

	/**
	 * @param string ...$names the names of the properties to remove.
	 * @return static this component.
	 */
	public function removeProperties(string ...$names): static
	{
		$names = array_map(strtoupper(...), $names);
		$this->_properties = array_values(array_filter($this->_properties, fn (TICalProperty $property) => !in_array($property->getName(), $names, true)));
		return $this;
	}

	/**
	 * @param ?string $name the component name, or null for all of them.
	 * @return TICalComponent[] the components inside this one, in order.
	 */
	public function getComponents(?string $name = null): array
	{
		if ($name === null) {
			return $this->_components;
		}
		$name = strtoupper($name);
		return array_values(array_filter($this->_components, fn (self $component) => $component->getName() === $name));
	}

	/**
	 * @param TICalComponent $component the component to add after the others.
	 * @return static this component.
	 */
	public function addComponent(self $component): static
	{
		$this->_components[] = $component;
		return $this;
	}

	/**
	 * @param TICalComponent[] $components the components to have inside this one.
	 * @return static this component.
	 */
	public function setComponents(array $components): static
	{
		$this->_components = [];
		foreach ($components as $component) {
			$this->addComponent($component);
		}
		return $this;
	}
}
